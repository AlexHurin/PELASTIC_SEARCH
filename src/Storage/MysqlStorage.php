<?php

namespace PElastic\Storage;

use PElastic\Search\FuzzyMatcher;

class MysqlStorage implements StorageInterface
{
    private const MAX_TERM_CACHE_SIZE = 100000;
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private \PDO $pdo;
    private string $charset;
    private string $collation;
    private string $termCollation;

    /** @var array<string, bool> */
    private array $initialized = [];

    /** @var array<string, array<string, int>> */
    private array $termIdCache = [];

    /** @var array<string, \PDOStatement> */
    private array $stmtCache = [];

    public function __construct(
        string $host,
        string $dbName,
        string $user,
        string $password,
        string $charset = 'utf8mb4',
        string $collation = 'utf8mb4_unicode_ci',
        ?\PDO $pdo = null
    ) {
        $this->charset = preg_replace('/[^a-zA-Z0-9_]/', '', $charset) ?: 'utf8mb4';
        $this->collation = preg_replace('/[^a-zA-Z0-9_]/', '', $collation) ?: 'utf8mb4_unicode_ci';
        // Use binary collation for normalized terms so 'и' != 'й' and UTF-8 B-tree prefix scans are exact
        $lowerCharset = strtolower($this->charset);
        $this->termCollation = match (true) {
            str_starts_with($lowerCharset, 'utf8mb4') => 'utf8mb4_bin',
            str_starts_with($lowerCharset, 'utf8mb3') => 'utf8mb3_bin',
            str_starts_with($lowerCharset, 'utf8') => 'utf8_bin',
            default => $this->collation,
        };

        if ($pdo !== null) {
            $this->pdo = $pdo;
        } else {
            $dsn = "mysql:host={$host};dbname={$dbName};charset={$this->charset}";
            $this->pdo = new \PDO($dsn, $user, $password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $this->pdo->exec("SET NAMES {$this->charset} COLLATE {$this->collation}");
        }
    }

    public function initialize(string $collection): void
    {
        $c = $this->validateCollection($collection);
        if (isset($this->initialized[$c])) {
            return;
        }

        $charset = $this->charset;
        $collation = $this->collation;
        $termCollation = $this->termCollation;

        // VARCHAR(191) guarantees universal compatibility with utf8mb4 across all MySQL/MariaDB versions
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `{$c}_documents` (
                id VARCHAR(191) PRIMARY KEY,
                fields_json LONGTEXT,
                length INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `{$c}_terms` (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                term VARCHAR(191) CHARACTER SET {$charset} COLLATE {$termCollation} NOT NULL UNIQUE,
                term_len SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                first_char VARCHAR(4) CHARACTER SET {$charset} COLLATE {$termCollation} NOT NULL DEFAULT '',
                last_char VARCHAR(4) CHARACTER SET {$charset} COLLATE {$termCollation} NOT NULL DEFAULT '',
                INDEX `idx_{$c}_terms_len_first` (term_len, first_char),
                INDEX `idx_{$c}_terms_len_last` (term_len, last_char)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$termCollation}
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `{$c}_postings` (
                term_id INT UNSIGNED NOT NULL,
                document_id VARCHAR(191) NOT NULL,
                frequency DOUBLE NOT NULL DEFAULT 1,
                PRIMARY KEY (term_id, document_id),
                INDEX `idx_{$c}_postings_doc` (document_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ");

        $this->migrateTermsTableIfNeeded($c);
        $this->initialized[$c] = true;
    }

    public function clear(string $collection): void
    {
        $c = $this->validateCollection($collection);

        $this->pdo->exec("DROP TABLE IF EXISTS `{$c}_postings`");
        $this->pdo->exec("DROP TABLE IF EXISTS `{$c}_terms`");
        $this->pdo->exec("DROP TABLE IF EXISTS `{$c}_documents`");

        unset($this->initialized[$c], $this->termIdCache[$c]);
        $this->clearStatementCache($c);

        $this->initialize($c);
    }

    public function beginTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
        }
    }

    public function commit(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    public function storeDocument(string $collection, string|int $docId, array $fields, int $length): void
    {
        $c = $this->validateCollection($collection);
        $stmt = $this->getStatement(
            $c,
            'store_doc',
            "INSERT INTO `{$c}_documents` (id, fields_json, length) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE fields_json = VALUES(fields_json), length = VALUES(length)"
        );

        $json = json_encode($fields, self::JSON_FLAGS);
        if ($json === false) {
            $json = '{}';
        }

        $stmt->execute([(string) $docId, $json, $length]);
    }

    public function storeTermFrequencies(string $collection, string|int $docId, array $termCounts): void
    {
        if (empty($termCounts)) {
            return;
        }

        $c = $this->validateCollection($collection);
        $termIds = $this->resolveTermIds($c, array_keys($termCounts));
        $docIdStr = (string) $docId;

        $rows = [];
        foreach ($termCounts as $term => $count) {
            if (!isset($termIds[$term])) {
                continue;
            }
            $rows[] = [$termIds[$term], $docIdStr, (float) $count];
        }

        $this->insertPostingRows($c, $rows);
    }

    public function storeDocumentsBatch(string $collection, array $documents): void
    {
        if (empty($documents)) {
            return;
        }

        $c = $this->validateCollection($collection);

        // 1. Resolve all term IDs in bulk
        $allTerms = [];
        foreach ($documents as $doc) {
            foreach ($doc['terms'] as $term => $freq) {
                $allTerms[$term] = true;
            }
        }
        $termIds = !empty($allTerms) ? $this->resolveTermIds($c, array_keys($allTerms)) : [];

        // 2. Multi-row UPSERT documents
        foreach (array_chunk($documents, 250) as $docChunk) {
            $placeholders = [];
            $params = [];
            foreach ($docChunk as $doc) {
                $placeholders[] = '(?, ?, ?)';
                $json = json_encode($doc['fields'], self::JSON_FLAGS);
                if ($json === false) {
                    $json = '{}';
                }
                $params[] = (string) $doc['id'];
                $params[] = $json;
                $params[] = (int) $doc['length'];
            }

            $sql = "INSERT INTO `{$c}_documents` (id, fields_json, length) VALUES "
                . implode(', ', $placeholders)
                . " ON DUPLICATE KEY UPDATE fields_json = VALUES(fields_json), length = VALUES(length)";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        // 3. Multi-row UPSERT postings
        $postingRows = [];
        foreach ($documents as $doc) {
            $docIdStr = (string) $doc['id'];
            foreach ($doc['terms'] as $term => $freq) {
                if (!isset($termIds[$term])) {
                    continue;
                }
                $postingRows[] = [$termIds[$term], $docIdStr, (float) $freq];
            }
        }

        $this->insertPostingRows($c, $postingRows);
    }

    public function deleteDocument(string $collection, string|int $docId): void
    {
        $c = $this->validateCollection($collection);
        $docIdStr = (string) $docId;

        $stmt = $this->getStatement($c, 'del_doc', "DELETE FROM `{$c}_documents` WHERE id = ?");
        $stmt->execute([$docIdStr]);

        $stmt = $this->getStatement($c, 'del_postings', "DELETE FROM `{$c}_postings` WHERE document_id = ?");
        $stmt->execute([$docIdStr]);
    }

    public function getTotalDocuments(string $collection): int
    {
        $c = $this->validateCollection($collection);
        return (int) $this->pdo->query("SELECT COUNT(*) FROM `{$c}_documents`")->fetchColumn();
    }

    public function getCollectionStats(string $collection): array
    {
        $c = $this->validateCollection($collection);
        $row = $this->pdo->query("SELECT COUNT(*) AS total_docs, COALESCE(AVG(length), 0) AS avg_length FROM `{$c}_documents`")->fetch(\PDO::FETCH_ASSOC);

        return [
            'total_docs' => (int) ($row['total_docs'] ?? 0),
            'avg_length' => (float) ($row['avg_length'] ?? 0.0),
        ];
    }

    public function getPostingsList(string $collection, string $term): array
    {
        $c = $this->validateCollection($collection);
        $stmt = $this->getStatement(
            $c,
            'get_postings',
            "SELECT p.document_id, p.frequency
             FROM `{$c}_postings` p
             JOIN `{$c}_terms` t ON t.id = p.term_id
             WHERE t.term = ?"
        );
        $stmt->execute([$term]);

        $postings = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $freq = (float) $row['frequency'];
            $postings[$row['document_id']] = (floor($freq) == $freq) ? (int) $freq : $freq;
        }
        return $postings;
    }

    public function getPostingsForTerms(string $collection, array $terms): array
    {
        if (empty($terms)) {
            return [];
        }

        $c = $this->validateCollection($collection);
        $terms = array_values(array_unique($terms));
        $result = [];

        foreach (array_chunk($terms, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("
                SELECT t.term, p.document_id, p.frequency, COALESCE(d.length, 0) AS doc_length
                FROM `{$c}_terms` t
                JOIN `{$c}_postings` p ON p.term_id = t.id
                LEFT JOIN `{$c}_documents` d ON d.id = p.document_id
                WHERE t.term IN ({$placeholders})
            ");
            $stmt->execute($chunk);

            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $result[$row['term']][$row['document_id']] = [
                    'frequency' => (float) $row['frequency'],
                    'length' => (int) $row['doc_length'],
                ];
            }
        }

        return $result;
    }

    public function getDocumentFields(string $collection, string|int $docId): ?array
    {
        $c = $this->validateCollection($collection);
        $stmt = $this->getStatement($c, 'get_doc_fields', "SELECT fields_json FROM `{$c}_documents` WHERE id = ?");
        $stmt->execute([(string) $docId]);
        $json = $stmt->fetchColumn();

        if (!is_string($json) || $json === '') {
            return null;
        }

        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function getDocumentsFields(string $collection, array $docIds): array
    {
        if (empty($docIds)) {
            return [];
        }

        $c = $this->validateCollection($collection);
        $ids = array_values(array_unique(array_map('strval', $docIds)));
        $result = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT id, fields_json FROM `{$c}_documents` WHERE id IN ({$placeholders})");
            $stmt->execute($chunk);

            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $decoded = is_string($row['fields_json']) ? json_decode($row['fields_json'], true) : null;
                if (is_array($decoded)) {
                    $result[$row['id']] = $decoded;
                }
            }
        }

        return $result;
    }

    public function getAllDocumentIds(string $collection, int $limit = 1000, int $offset = 0): array
    {
        $c = $this->validateCollection($collection);
        $stmt = $this->pdo->prepare("SELECT id FROM `{$c}_documents` LIMIT :limit OFFSET :offset");
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function findSimilarTerms(string $collection, string $term, int $maxDistance): array
    {
        return array_keys($this->findSimilarTermsWithDistance($collection, $term, $maxDistance));
    }

    public function findSimilarTermsWithDistance(string $collection, string $term, int $maxDistance): array
    {
        if ($maxDistance <= 0 || $term === '') {
            return [];
        }

        $c = $this->validateCollection($collection);
        $len = mb_strlen($term, 'UTF-8');
        $minLen = max(1, $len - $maxDistance);
        $maxLen = $len + $maxDistance;

        if ($maxDistance === 1 && $len >= 3) {
            $firstChar = mb_substr($term, 0, 1, 'UTF-8');
            $lastChar = mb_substr($term, -1, 1, 'UTF-8');

            $stmt = $this->getStatement(
                $c,
                'similar_d1',
                "SELECT term FROM `{$c}_terms` WHERE term_len BETWEEN ? AND ? AND first_char = ?
                 UNION
                 SELECT term FROM `{$c}_terms` WHERE term_len BETWEEN ? AND ? AND last_char = ?"
            );
            $stmt->execute([$minLen, $maxLen, $firstChar, $minLen, $maxLen, $lastChar]);
        } else {
            $stmt = $this->getStatement(
                $c,
                'similar_dn',
                "SELECT term FROM `{$c}_terms` WHERE term_len BETWEEN ? AND ?"
            );
            $stmt->execute([$minLen, $maxLen]);
        }

        $similar = [];
        while (($dbTerm = $stmt->fetchColumn()) !== false) {
            $dbTerm = (string) $dbTerm;
            $dist = FuzzyMatcher::distance($term, $dbTerm, $maxDistance);
            if ($dist <= $maxDistance) {
                $similar[$dbTerm] = $dist;
            }
        }

        asort($similar);
        return $similar;
    }

    public function findPrefixTerms(string $collection, string $prefix, int $limit = 50): array
    {
        if ($prefix === '' || $limit <= 0) {
            return [];
        }

        $c = $this->validateCollection($collection);
        $upperBound = FuzzyMatcher::nextPrefixBound($prefix);
        $fetchLimit = min($limit * 3, 200);

        if ($upperBound !== null) {
            $stmt = $this->pdo->prepare(
                "SELECT term, term_len FROM `{$c}_terms` WHERE term > ? AND term < ? ORDER BY term ASC LIMIT ?"
            );
            $stmt->bindValue(1, $prefix, \PDO::PARAM_STR);
            $stmt->bindValue(2, $upperBound, \PDO::PARAM_STR);
            $stmt->bindValue(3, $fetchLimit, \PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $escaped = addcslashes($prefix, '%_\\');
            $stmt = $this->pdo->prepare(
                "SELECT term, term_len FROM `{$c}_terms` WHERE term LIKE ? AND term != ? ORDER BY term ASC LIMIT ?"
            );
            $stmt->bindValue(1, $escaped . '%', \PDO::PARAM_STR);
            $stmt->bindValue(2, $prefix, \PDO::PARAM_STR);
            $stmt->bindValue(3, $fetchLimit, \PDO::PARAM_INT);
            $stmt->execute();
        }

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }

        // Guard in case legacy table uses a non-binary collation
        $rows = array_values(array_filter($rows, static fn(array $r): bool => str_starts_with((string) $r['term'], $prefix) && $r['term'] !== $prefix));

        usort($rows, static fn(array $a, array $b): int => ((int) $a['term_len']) <=> ((int) $b['term_len']));

        $results = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $results[] = (string) $row['term'];
        }
        return $results;
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: float}> $postingRows
     */
    private function insertPostingRows(string $c, array $postingRows): void
    {
        foreach (array_chunk($postingRows, 500) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $row) {
                $placeholders[] = '(?, ?, ?)';
                $params[] = $row[0];
                $params[] = $row[1];
                $params[] = $row[2];
            }

            $sql = "INSERT INTO `{$c}_postings` (term_id, document_id, frequency) VALUES "
                . implode(', ', $placeholders)
                . " ON DUPLICATE KEY UPDATE frequency = VALUES(frequency)";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }
    }

    /**
     * @param string[] $terms
     * @return array<string, int>
     */
    private function resolveTermIds(string $collection, array $terms): array
    {
        if (!isset($this->termIdCache[$collection])) {
            $this->termIdCache[$collection] = [];
        }

        if (count($this->termIdCache[$collection]) > self::MAX_TERM_CACHE_SIZE) {
            $this->termIdCache[$collection] = array_slice($this->termIdCache[$collection], -50000, null, true);
        }

        $resolved = [];
        $missing = [];
        $keyMap = [];

        foreach ($terms as $rawTerm) {
            $rawTerm = (string) $rawTerm;
            if ($rawTerm === '') {
                continue;
            }
            $term = (mb_strlen($rawTerm, 'UTF-8') > 191) ? mb_substr($rawTerm, 0, 191, 'UTF-8') : $rawTerm;
            $keyMap[$term][] = $rawTerm;

            if (isset($this->termIdCache[$collection][$term])) {
                $resolved[$rawTerm] = $this->termIdCache[$collection][$term];
            } else {
                $missing[$term] = true;
            }
        }

        if (empty($missing)) {
            return $resolved;
        }

        $missingList = array_keys($missing);

        foreach (array_chunk($missingList, 250) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $term) {
                $placeholders[] = '(?, ?, ?, ?)';
                $params[] = $term;
                $params[] = mb_strlen($term, 'UTF-8');
                $params[] = mb_substr($term, 0, 1, 'UTF-8');
                $params[] = mb_substr($term, -1, 1, 'UTF-8');
            }

            $sql = "INSERT IGNORE INTO `{$collection}_terms` (term, term_len, first_char, last_char) VALUES " . implode(', ', $placeholders);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        foreach (array_chunk($missingList, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT id, term FROM `{$collection}_terms` WHERE term IN ({$placeholders})");
            $stmt->execute($chunk);

            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $t = (string) $row['term'];
                $id = (int) $row['id'];
                $this->termIdCache[$collection][$t] = $id;
                foreach ($keyMap[$t] ?? [$t] as $origKey) {
                    $resolved[$origKey] = $id;
                }
            }
        }

        return $resolved;
    }

    /**
     * Automatically migrates legacy MySQL _terms tables created before term_len/first_char/last_char existed.
     */
    private function migrateTermsTableIfNeeded(string $c): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
        );
        $stmt->execute(["{$c}_terms"]);
        $existingCols = array_flip($stmt->fetchAll(\PDO::FETCH_COLUMN));

        $needsBackfill = false;
        if (!isset($existingCols['term_len'])) {
            $this->pdo->exec("ALTER TABLE `{$c}_terms` ADD COLUMN term_len SMALLINT UNSIGNED NOT NULL DEFAULT 0");
            $needsBackfill = true;
        }
        if (!isset($existingCols['first_char'])) {
            $this->pdo->exec("ALTER TABLE `{$c}_terms` ADD COLUMN first_char VARCHAR(4) CHARACTER SET {$this->charset} COLLATE {$this->termCollation} NOT NULL DEFAULT ''");
            $needsBackfill = true;
        }
        if (!isset($existingCols['last_char'])) {
            $this->pdo->exec("ALTER TABLE `{$c}_terms` ADD COLUMN last_char VARCHAR(4) CHARACTER SET {$this->charset} COLLATE {$this->termCollation} NOT NULL DEFAULT ''");
            $needsBackfill = true;
        }

        if ($needsBackfill) {
            $this->pdo->exec("UPDATE `{$c}_terms` SET term_len = CHAR_LENGTH(term), first_char = LEFT(term, 1), last_char = RIGHT(term, 1) WHERE term_len = 0 AND term != ''");
            try {
                $this->pdo->exec("ALTER TABLE `{$c}_terms` ADD INDEX `idx_{$c}_terms_len_first` (term_len, first_char), ADD INDEX `idx_{$c}_terms_len_last` (term_len, last_char)");
            } catch (\PDOException) {
                // Index already exists
            }
        }
    }

    private function getStatement(string $collection, string $key, string $sql): \PDOStatement
    {
        $cacheKey = $collection . ':' . $key;
        if (!isset($this->stmtCache[$cacheKey])) {
            $this->stmtCache[$cacheKey] = $this->pdo->prepare($sql);
        }
        return $this->stmtCache[$cacheKey];
    }

    private function clearStatementCache(string $collection): void
    {
        $prefix = $collection . ':';
        foreach (array_keys($this->stmtCache) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset($this->stmtCache[$k]);
            }
        }
    }

    private function validateCollection(string $collection): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $collection)) {
            throw new \InvalidArgumentException(
                "Invalid collection name '{$collection}'. Only ASCII letters, digits, and underscores are allowed."
            );
        }
        return $collection;
    }
}
