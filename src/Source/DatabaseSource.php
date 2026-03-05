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

    public function __construct(PDO $pdo, string $table, string $idColumn = 'id', array $columns = [], int $chunkSize = 1000)
    {
        $this->pdo = $pdo;
        $this->table = $table;
        $this->idColumn = $idColumn;
        $this->columns = $columns;
        $this->chunkSize = $chunkSize;
    }

    public function getIdColumn(): string
    {
        return $this->idColumn;
    }

    public function getDocuments(): \Generator
    {
        $columnsSelect = '*';
        if (!empty($this->columns)) {
            $cols = array_merge([$this->idColumn], $this->columns);
            $cols = array_unique($cols);
            $columnsSelect = implode(', ', $cols);
        }

        $offset = 0;

        while (true) {
            $stmt = $this->pdo->prepare("SELECT {$columnsSelect} FROM {$this->table} LIMIT :limit OFFSET :offset");
            $stmt->bindValue(':limit', $this->chunkSize, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                break; // No more rows
            }

            foreach ($rows as $row) {
                $id = $row[$this->idColumn];
                yield new Document((string) $id, $row);
            }

            $offset += $this->chunkSize;
        }
    }
}
