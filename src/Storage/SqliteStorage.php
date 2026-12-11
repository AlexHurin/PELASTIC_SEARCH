<?php

namespace PElastic\Storage;

use PElastic\Search\FuzzyMatcher;

class SqliteStorage implements StorageInterface
{
    private const MAX_TERM_CACHE_SIZE = 100000;
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private \PDO $pdo;

    /** @var array<string, bool> */
    private array $initialized = [];

    /** @var array<string, array<string, int>> Collection => [term => term_id] */
    private array $termIdCache = [];

    /** @var array<string, \PDOStatement> */
    private array $stmtCache = [];

    public function __construct(string $dbPath)
    {
        $this->pdo = new \PDO('sqlite:' . $dbPath);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        // Apply high-performance, concurrency-safe SQLite PRAGMAs
        try {
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            if ($dbPath !== ':memory:') {
                $this->pdo->exec('PRAGMA journal_mode = WAL');
            }
            $this->pdo->exec('PRAGMA synchronous = NORMAL');
            $this->pdo->exec('PRAGMA temp_store = MEMORY');
            $this->pdo->exec('PRAGMA cache_size = -32000');
        } catch (\PDOException) {
            // Safe fallback on read-only or restricted environments
        }
    }

    public function initialize(string $collection): void
    {
        $c = $this->validateCollection($collection);
        if (isset($this->initialized[$c])) {
            return;
        }

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS \"{$c}_documents\" (
                id TEXT PRIMARY KEY,
                fields_json TEXT,
                length INTEGER
            );
            CREATE TABLE IF NOT EXISTS \"{$c}_terms\" (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                term TEXT UNIQUE,
                term_len INTEGER,
                first_char TEXT,
                last_char TEXT
            );
            CREATE TABLE IF NOT EXISTS \"{$c}_postings\" (
                term_id INTEGER,
                document_id TEXT,
                frequency REAL,
                PRIMARY KEY (term_id, document_id)
            );
            CREATE INDEX IF NOT EXISTS \"idx_{$c}_postings_doc\" ON \"{$c}_postings\" (document_id);
        ");

        // Seamlessly migrate legacy _terms tables created without term_len / first_char / last_char
        $this->migrateTermsTableIfNeeded($c);

        $this->pdo->exec("
            CREATE INDEX IF NOT EXISTS \"idx_{$c}_terms_len_first\" ON \"{$c}_terms\" (term_len, first_char);
            CREATE INDEX IF NOT EXISTS \"idx_{$c}_terms_len_last\" ON \"{$c}_terms\" (term_len, last_char);
        ");

        $this->initialized[$c] = true;
    }

    public function clear(string $collection): void
    {
        $c = $this->validateCollection($collection);

        $this->pdo->exec("DROP TABLE IF EXISTS \"{$c}_postings\"");
        $this->pdo->exec("DROP TABLE IF EXISTS \"{$c}_terms\"");
        $this->pdo->exec("DROP TABLE IF EXISTS \"{$c}_documents\"");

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
            "INSERT OR REPLACE INTO \"{$c}_documents\" (id, fields_json, length) VALUES (?, ?, ?)"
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

        $insertPostingStmt = $this->getStatement(
            $c,
            'store_posting',
            "INSERT OR REPLACE INTO \"{$c}_postings\" (term_id, document_id, frequency) VALUES (?, ?, ?)"
        );

        $docIdStr = (string) $docId;
        foreach ($termCounts as $term => $count) {
            if (!isset($termIds[$term])) {
                continue;
            }
            $insertPostingStmt->execute([$termIds[$term], $docIdStr, (float) $count]);
        }
    }

    public function storeDocumentsBatch(string $collection, array $documents): void
    {
        if (empty($documents)) {
            return;
        }

        $c = $this->validateCollection($collection);

        // 1. Gather all distinct terms across the entire batch and resolve term IDs in bulk
        $allTerms = [];
        foreach ($documents as $doc) {
            foreach ($doc['terms'] as $term => $freq) {
                $allTerms[$term] = true;
            }
        }

        $termIds = !empty($allTerms) ? $this->resolveTermIds($c, array_keys($allTerms)) : [];

        // 2. Multi-row INSERT OR REPLACE for documents (200 rows * 3 params = 600 <= 999)
        foreach (array_chunk($documents, 200) as $docChunk) {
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

            $sql = "INSERT OR REPLACE INTO \"{$c}_documents\" (id, fields_json, length) VALUES " . implode(', ', $placeholders);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        // 3. Multi-row INSERT OR REPLACE for postings (250 rows * 3 params = 750 <= 999)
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

        foreach (array_chunk($postingRows, 250) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $row) {
                $placeholders[] = '(?, ?, ?)';
                $params[] = $row[0];
                $params[] = $row[1];
                $params[] = $row[2];
            }

            $sql = "INSERT OR REPLACE INTO \"{$c}_postings\" (term_id, document_id, frequency) VALUES " . implode(', ', $placeholders);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }
    }

    public function deleteDocument(string $collection, string|int $docId): void
    {
        $c = $this->validateCollection($collection);
        $docIdStr = (string) $docId;

        $stmt = $this->getStatement($c, 'del_doc', "DELETE FROM \"{$c}_documents\" WHERE id = ?");
        $stmt->execute([$docIdStr]);

        $stmt = $this->getStatement($c, 'del_postings', "DELETE FROM \"{$c}_postings\" WHERE document_id = ?");
        $stmt->execute([$docIdStr]);
    }

    public function getTotalDocuments(string $collection): int
    {
        $c = $this->validateCollection($collection);
        return (int) $this->pdo->query("SELECT COUNT(*) FROM \"{$c}_documents\"")->fetchColumn();
    }

    public function getCollectionStats(string $collection): array
    {
        $c = $this->validateCollection($collection);
        $row = $this->pdo->query("SELECT COUNT(*) AS total_docs, COALESCE(AVG(length), 0) AS avg_length FROM \"{$c}_documents\"")->fetch(\PDO::FETCH_ASSOC);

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
             FROM \"{$c}_postings\" p
             JOIN \"{$c}_terms\" t ON t.id = p.term_id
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
                FROM \"{$c}_terms\" t
                JOIN \"{$c}_postings\" p ON p.term_id = t.id
                LEFT JOIN \"{$c}_documents\" d ON d.id = p.document_id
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
        $stmt = $this->getStatement($c, 'get_doc_fields', "SELECT fields_json FROM \"{$c}_documents\" WHERE id = ?");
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
            $stmt = $this->pdo->prepare("SELECT id, fields_json FROM \"{$c}_documents\" WHERE id IN ({$placeholders})");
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
        $stmt = $this->pdo->prepare("SELECT id FROM \"{$c}_documents\" LIMIT :limit OFFSET :offset");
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

        // Lossless SQL pre-filter: for edit distance 1 on words of length >= 3,
        // at least one of first_char or last_char MUST match (including transpositions!).
        if ($maxDistance === 1 && $len >= 3) {
            $firstChar = mb_substr($term, 0, 1, 'UTF-8');
            $lastChar = mb_substr($term, -1, 1, 'UTF-8');

            $stmt = $this->getStatement(
                $c,
                'similar_d1',
                "SELECT term FROM \"{$c}_terms\" WHERE term_len BETWEEN ? AND ? AND first_char = ?
                 UNION
                 SELECT term FROM \"{$c}_terms\" WHERE term_len BETWEEN ? AND ? AND last_char = ?"
            );
            $stmt->execute([$minLen, $maxLen, $firstChar, $minLen, $maxLen, $lastChar]);
        } else {
            $stmt = $this->getStatement(
                $c,
                'similar_dn',
                "SELECT term FROM \"{$c}_terms\" WHERE term_len BETWEEN ? AND ?"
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
                "SELECT term, term_len FROM \"{$c}_terms\" WHERE term > ? AND term < ? ORDER BY term ASC LIMIT ?"
            );
            $stmt->bindValue(1, $prefix, \PDO::PARAM_STR);
            $stmt->bindValue(2, $upperBound, \PDO::PARAM_STR);
            $stmt->bindValue(3, $fetchLimit, \PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->pdo->prepare(
                "SELECT term, term_len FROM \"{$c}_terms\" WHERE term > ? ORDER BY term ASC LIMIT ?"
            );
            $stmt->bindValue(1, $prefix, \PDO::PARAM_STR);
            $stmt->bindValue(2, $fetchLimit, \PDO::PARAM_INT);
            $stmt->execute();
        }

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }

        // Prefer shorter completions (closest to the typed prefix)
        usort($rows, static fn(array $a, array $b): int => ((int) $a['term_len']) <=> ((int) $b['term_len']));

        $results = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $results[] = (string) $row['term'];
        }
        return $results;
    }

    /**
     * Resolve term strings to integer IDs in bulk, utilizing the in-memory cache.
     *
     * @param string[] $terms
     * @return array<string, int>
     */
    private function resolveTermIds(string $collection, array $terms): array
    {
        if (!isset($this->termIdCache[$collection])) {
            $this->termIdCache[$collection] = [];
        }

        // Cap cache memory on very large vocabularies
        if (count($this->termIdCache[$collection]) > self::MAX_TERM_CACHE_SIZE) {
            $this->termIdCache[$collection] = array_slice($this->termIdCache[$collection], -50000, null, true);
        }

        $resolved = [];
        $missing = [];

        foreach ($terms as $term) {
            $term = (string) $term;
            if ($term === '') {
                continue;
            }
            if (isset($this->termIdCache[$collection][$term])) {
                $resolved[$term] = $this->termIdCache[$collection][$term];
            } else {
                $missing[$term] = true;
            }
        }

        if (empty($missing)) {
            return $resolved;
        }

        $missingList = array_keys($missing);

        // Bulk INSERT OR IGNORE (200 rows * 4 params = 800 <= 999)
        foreach (array_chunk($missingList, 200) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $term) {
                $len = mb_strlen($term, 'UTF-8');
                $first = mb_substr($term, 0, 1, 'UTF-8');
                $last = mb_substr($term, -1, 1, 'UTF-8');
                $placeholders[] = '(?, ?, ?, ?)';
                $params[] = $term;
                $params[] = $len;
                $params[] = $first;
                $params[] = $last;
            }

            $sql = "INSERT OR IGNORE INTO \"{$collection}_terms\" (term, term_len, first_char, last_char) VALUES " . implode(', ', $placeholders);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        // Bulk SELECT IDs (500 terms per query)
        foreach (array_chunk($missingList, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT id, term FROM \"{$collection}_terms\" WHERE term IN ({$placeholders})");
            $stmt->execute($chunk);

            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $t = (string) $row['term'];
                $id = (int) $row['id'];
                $this->termIdCache[$collection][$t] = $id;
                $resolved[$t] = $id;
            }
        }

        return $resolved;
    }

    /**
     * Automatically adds term_len, first_char, last_char columns and backfills existing rows
     * when opening an SQLite database created by an earlier version of PElastic.
     */
    private function migrateTermsTableIfNeeded(string $c): void
    {
        $cols = $this->pdo->query("PRAGMA table_info(\"{$c}_terms\")")->fetchAll(\PDO::FETCH_COLUMN, 1);
        $existingCols = array_flip($cols);

        $needsBackfill = false;
        if (!isset($existingCols['term_len'])) {
            $this->pdo->exec("ALTER TABLE \"{$c}_terms\" ADD COLUMN term_len INTEGER");
            $needsBackfill = true;
        }
        if (!isset($existingCols['first_char'])) {
            $this->pdo->exec("ALTER TABLE \"{$c}_terms\" ADD COLUMN first_char TEXT");
            $needsBackfill = true;
        }
        if (!isset($existingCols['last_char'])) {
            $this->pdo->exec("ALTER TABLE \"{$c}_terms\" ADD COLUMN last_char TEXT");
            $needsBackfill = true;
        }

        if (!$needsBackfill) {
            return;
        }

        // Backfill in UTF-8 inside a transaction
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $select = $this->pdo->query("SELECT id, term FROM \"{$c}_terms\" WHERE term_len IS NULL OR first_char IS NULL");
            $update = $this->pdo->prepare("UPDATE \"{$c}_terms\" SET term_len = ?, first_char = ?, last_char = ? WHERE id = ?");

            while ($row = $select->fetch(\PDO::FETCH_ASSOC)) {
                $t = (string) $row['term'];
                $update->execute([
                    mb_strlen($t, 'UTF-8'),
                    mb_substr($t, 0, 1, 'UTF-8'),
                    mb_substr($t, -1, 1, 'UTF-8'),
                    (int) $row['id'],
                ]);
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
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
