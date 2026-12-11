<?php

namespace PElastic\Source;

use PElastic\Document;
use PDO;

class DatabaseSource implements SourceInterface
{
    private PDO $pdo;
    private string $table;
    private string $idColumn;
    private array $columns;
    private int $chunkSize;
    private ?string $whereClause;

    public function __construct(
        PDO $pdo,
        string $table,
        string $idColumn = 'id',
        array $columns = [],
        int $chunkSize = 1000,
        ?string $whereClause = null
    ) {
        $this->pdo = $pdo;
        $this->table = $table;
        $this->idColumn = $idColumn;
        $this->columns = $columns;
        $this->chunkSize = max(1, $chunkSize);
        $this->whereClause = $whereClause;
    }

    public function getIdColumn(): string
    {
        return $this->idColumn;
    }

    public function getDocuments(): \Generator
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $quotedTable = $this->quoteIdentifier($this->table, $driver);
        $quotedId = $this->quoteIdentifier($this->idColumn, $driver);

        $columnsSelect = '*';
        if (!empty($this->columns)) {
            $cols = [];
            // Support both ['title', 'content'] and weighted ['title' => 3.0, 'content' => 1.0]
            foreach ($this->columns as $key => $val) {
                $cols[] = is_string($key) ? $key : (string) $val;
            }
            $cols = array_values(array_unique(array_merge([$this->idColumn], $cols)));
            $columnsSelect = implode(', ', array_map(fn(string $col): string => $this->quoteIdentifier($col, $driver), $cols));
        }

        // Use O(N) keyset pagination (WHERE id > :lastId ORDER BY id ASC LIMIT :limit)
        // which avoids O(N^2) OFFSET scans on large tables while guaranteeing deterministic order.
        $lastId = null;
        $hasLastId = false;

        $baseWhere = ($this->whereClause !== null && trim($this->whereClause) !== '')
            ? "({$this->whereClause})"
            : null;

        while (true) {
            $conditions = [];
            if ($baseWhere !== null) {
                $conditions[] = $baseWhere;
            }
            if ($hasLastId) {
                $conditions[] = "{$quotedId} > :last_id";
            }

            $whereSql = !empty($conditions) ? (' WHERE ' . implode(' AND ', $conditions)) : '';
            $sql = "SELECT {$columnsSelect} FROM {$quotedTable}{$whereSql} ORDER BY {$quotedId} ASC LIMIT :limit";

            $stmt = $this->pdo->prepare($sql);
            if ($hasLastId) {
                $paramType = is_int($lastId) ? PDO::PARAM_INT : PDO::PARAM_STR;
                $stmt->bindValue(':last_id', $lastId, $paramType);
            }
            $stmt->bindValue(':limit', $this->chunkSize, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                break;
            }

            foreach ($rows as $row) {
                $rawId = $row[$this->idColumn];
                yield new Document((string) $rawId, $row);
                $lastId = $rawId;
                $hasLastId = true;
            }

            if (count($rows) < $this->chunkSize) {
                break;
            }
        }
    }

    private function quoteIdentifier(string $identifier, string $driver): string
    {
        // Support schema.table notation cleanly
        $parts = explode('.', $identifier);
        $quoted = [];

        foreach ($parts as $part) {
            $clean = trim($part, " \t\n\r\0\x0B`\"[]");
            if ($clean === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $clean)) {
                throw new \InvalidArgumentException("Invalid SQL identifier: '{$identifier}'");
            }
            $quoted[] = ($driver === 'mysql') ? "`{$clean}`" : "\"{$clean}\"";
        }

        return implode('.', $quoted);
    }
}
