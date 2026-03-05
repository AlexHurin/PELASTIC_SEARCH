<?php

namespace PElastic\Storage;

class MysqlStorage implements StorageInterface
{
    private \PDO $pdo;
    private string $charset;
    private string $collation;

    public function __construct(string $host, string $dbName, string $user, string $password, string $charset = 'utf8mb4', string $collation = 'utf8mb4_unicode_ci')
    {
        $this->charset = $charset;
        $this->collation = $collation;
        $dsn = "mysql:host=$host;dbname=$dbName;charset=$charset";
        $this->pdo = new \PDO($dsn, $user, $password);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function initialize(string $collection): void
    {
        $charset = $this->charset;
        $collation = $this->collation;

        // Use VARCHAR(255) instead of TEXT for keys in MySQL
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$collection}_documents (
                id VARCHAR(255) PRIMARY KEY,
                fields_json LONGTEXT,
                length INT
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation};
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$collection}_terms (
                id INT AUTO_INCREMENT PRIMARY KEY,
                term VARCHAR(255) UNIQUE
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation};
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$collection}_postings (
                term_id INT,
                document_id VARCHAR(255),
                frequency INT,
                PRIMARY KEY (term_id, document_id),
                INDEX idx_{$collection}_postings_term (term_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation};
        ");
        // Add an index on the 'term' column in the _terms table for faster lookups
        $this->pdo->exec("CREATE INDEX idx_{$collection}_terms_term ON {$collection}_terms (term);");
    }

    public function clear(string $collection): void
    {
        $this->pdo->exec("DROP TABLE IF EXISTS `{$collection}_documents`");
        $this->pdo->exec("DROP TABLE IF EXISTS `{$collection}_terms`"); // Also drop terms table
        $this->pdo->exec("DROP TABLE IF EXISTS `{$collection}_postings`");
        $this->initialize($collection);
    }

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function storeDocument(string $collection, string|int $docId, array $fields, int $length): void
    {
        // MySQL uses REPLACE INTO similar to SQLite's INSERT OR REPLACE
        $stmt = $this->pdo->prepare("REPLACE INTO {$collection}_documents (id, fields_json, length) VALUES (?, ?, ?)");
        $stmt->execute([(string) $docId, json_encode($fields), $length]);
    }

    public function storeTermFrequencies(string $collection, string|int $docId, array $termCounts): void
    {
        // MySQL uses INSERT IGNORE
        $insertTermStmt = $this->pdo->prepare("INSERT IGNORE INTO {$collection}_terms (term) VALUES (?)");
        $selectTermStmt = $this->pdo->prepare("SELECT id FROM {$collection}_terms WHERE term = ?");
        $insertPostingStmt = $this->pdo->prepare("REPLACE INTO {$collection}_postings (term_id, document_id, frequency) VALUES (?, ?, ?)");

        foreach ($termCounts as $term => $count) {
            $insertTermStmt->execute([$term]);
            $selectTermStmt->execute([$term]);
            $termId = $selectTermStmt->fetchColumn();

            $insertPostingStmt->execute([$termId, (string) $docId, $count]);
        }
    }

    public function deleteDocument(string $collection, string|int $docId): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM {$collection}_documents WHERE id = ?");
        $stmt->execute([(string) $docId]);

        $stmt = $this->pdo->prepare("DELETE FROM {$collection}_postings WHERE document_id = ?");
        $stmt->execute([(string) $docId]);
    }

    public function getTotalDocuments(string $collection): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$collection}_documents")->fetchColumn();
    }

    public function getPostingsList(string $collection, string $term): array
    {
        $stmt = $this->pdo->prepare("
            SELECT p.document_id, p.frequency 
            FROM {$collection}_postings p
            JOIN {$collection}_terms t ON t.id = p.term_id
            WHERE t.term = ?
        ");
        $stmt->execute([$term]);

        $postings = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $postings[$row['document_id']] = (int) $row['frequency'];
        }
        return $postings;
    }

    public function getDocumentFields(string $collection, string|int $docId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT fields_json FROM {$collection}_documents WHERE id = ?");
        $stmt->execute([(string) $docId]);
        $json = $stmt->fetchColumn();

        return $json ? json_decode($json, true) : null;
    }

    public function findSimilarTerms(string $collection, string $term, int $maxDistance): array
    {
        $len = mb_strlen($term, 'UTF-8');
        $minLen = max(1, $len - $maxDistance);
        $maxLen = $len + $maxDistance;

        // Fetch terms within possible length range to minimize Levenshtein calculations
        $stmt = $this->pdo->prepare("SELECT term FROM {$collection}_terms WHERE CHAR_LENGTH(term) BETWEEN CAST(? AS UNSIGNED) AND CAST(? AS UNSIGNED)");
        $stmt->execute([$minLen, $maxLen]);

        $similar = [];
        while ($dbTerm = $stmt->fetchColumn()) {
            if (levenshtein($term, $dbTerm) <= $maxDistance) {
                $similar[] = $dbTerm;
            }
        }
        return $similar;
    }
}
