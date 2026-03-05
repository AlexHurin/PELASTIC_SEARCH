<?php

namespace PElastic\Storage;

class SqliteStorage implements StorageInterface
{
    private \PDO $pdo;

    public function __construct(string $dbPath)
    {
        $this->pdo = new \PDO("sqlite:" . $dbPath);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function initialize(string $collection): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$collection}_documents (
                id TEXT PRIMARY KEY,
                fields_json TEXT,
                length INTEGER
            );
            CREATE TABLE IF NOT EXISTS {$collection}_terms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                term TEXT UNIQUE
            );
            CREATE TABLE IF NOT EXISTS {$collection}_postings (
                term_id INTEGER,
                document_id TEXT,
                frequency INTEGER,
                PRIMARY KEY (term_id, document_id)
            );
            CREATE INDEX IF NOT EXISTS idx_{$collection}_postings_term ON {$collection}_postings (term)
        ");
    }

    public function clear(string $collection): void
    {
        $this->pdo->exec("DROP TABLE IF EXISTS {$collection}_documents");
        $this->pdo->exec("DROP TABLE IF EXISTS {$collection}_postings");
        $this->initialize($collection); // recreate empty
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
        $stmt = $this->pdo->prepare("INSERT OR REPLACE INTO {$collection}_documents (id, fields_json, length) VALUES (?, ?, ?)");
        $stmt->execute([(string) $docId, json_encode($fields), $length]);
    }

    public function storeTermFrequencies(string $collection, string|int $docId, array $termCounts): void
    {
        $insertTermStmt = $this->pdo->prepare("INSERT OR IGNORE INTO {$collection}_terms (term) VALUES (?)");
        $selectTermStmt = $this->pdo->prepare("SELECT id FROM {$collection}_terms WHERE term = ?");
        $insertPostingStmt = $this->pdo->prepare("INSERT OR REPLACE INTO {$collection}_postings (term_id, document_id, frequency) VALUES (?, ?, ?)");

        foreach ($termCounts as $term => $count) {
            $insertTermStmt->execute([$term]);
            $selectTermStmt->execute([$term]);
            $termId = $selectTermStmt->fetchColumn();

            $insertPostingStmt->execute([$termId, (string) $docId, $count]);
        }
    }

    public function deleteDocument(string $collection, string|int $docId): void
    {
        // Delete document metadata
        $stmt = $this->pdo->prepare("DELETE FROM {$collection}_documents WHERE id = ?");
        $stmt->execute([(string) $docId]);

        // Delete associated postings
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

        $stmt = $this->pdo->prepare("SELECT term FROM {$collection}_terms WHERE length(term) BETWEEN CAST(? AS INTEGER) AND CAST(? AS INTEGER)");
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
