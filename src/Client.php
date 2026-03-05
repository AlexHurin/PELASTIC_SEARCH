<?php

namespace PElastic;

use PElastic\Storage\SqliteStorage;
use PElastic\Storage\MysqlStorage;
use PElastic\Storage\StorageInterface;
use PElastic\Source\DatabaseSource;

class Client
{
    private Config $config;
    /** @var StorageInterface[] */
    private array $storages = [];

    public function __construct(string|array|Config $config)
    {
        if ($config instanceof Config) {
            $this->config = $config;
        } elseif (is_string($config) && file_exists($config)) {
            $this->config = Config::fromFile($config);
        } else {
            $this->config = new Config((array) $config);
        }
    }

    /**
     * Rebuilds or Delta-Syncs the entire collection from the Source database.
     * Use rebuild() instead to completely scratch and rewrite the index for the collection.
     */
    public function indexAll(string $collection, bool $sync = false): int
    {
        $engine = $this->getEngine($collection);
        $source = $this->getSource($collection);

        $fieldsToIndex = $this->config->get("indexes.{$collection}.fields", []);

        return $engine->indexFromSource($source, $fieldsToIndex, $sync);
    }

    /**
     * Completely clears out a collection from the storage (drops the tables).
     * Useful if the index format changed or the database is out of sync.
     */
    public function clean(string $collection): void
    {
        $storage = $this->getStorage();
        $storage->clear($collection);
    }

    /**
     * Cleans the old index completely and indexes it from scratch.
     * This is the safest way to reset if the DB and Index became desynchronized.
     */
    public function rebuild(string $collection): int
    {
        $this->clean($collection);
        return $this->indexAll($collection, false);
    }

    /**
     * Search a specific collection
     */
    public function search(string $collection, string $query, int $limit = 10, array $filters = []): array
    {
        $engine = $this->getEngine($collection);
        $returnField = $this->config->get("indexes.{$collection}.return_field", 'id');
        $fuzziness = $this->config->get("indexes.{$collection}.fuzziness", 0);

        return $engine->search($query, $returnField, $limit, $fuzziness, $filters);
    }

    /**
     * Syncs a single document (add/update) into the index directly without reading from Source array.
     */
    public function syncDocument(string $collection, array|object $data): string|int
    {
        $engine = $this->getEngine($collection);
        $idColumn = $this->config->get("indexes.{$collection}.source.id_column", 'id');
        $fieldsToIndex = $this->config->get("indexes.{$collection}.fields", []);

        return $engine->syncDocument($data, $idColumn, $fieldsToIndex);
    }

    /**
     * Deletes a document from the index
     */
    public function deleteDocument(string $collection, string|int $docId): void
    {
        $storage = $this->getStorage();
        $storage->deleteDocument($collection, $docId);
    }

    private function getEngine(string $collection): Engine
    {
        $storage = $this->getStorage();

        // Ensure tables exist for this collection
        $storage->initialize($collection);

        $index = new Index($storage, $collection);

        $charset = $this->config->get('source.charset', 'UTF-8');
        $transliterate = $this->config->get("indexes.{$collection}.transliterate", false);
        $tokenizer = new Tokenizer($charset, $transliterate);

        return new Engine($index, $tokenizer, $storage);
    }

    private function getSource(string $collection): DatabaseSource
    {
        // For simplicity, assuming source PDO is shared globally, but table specs are per collection
        $dsn = $this->config->get('source.dsn');
        $user = $this->config->get('source.user');
        $pass = $this->config->get('source.password');

        $pdo = new \PDO($dsn, $user, $pass);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $table = $this->config->get("indexes.{$collection}.source.table", $collection);
        $idColumn = $this->config->get("indexes.{$collection}.source.id_column", 'id');
        $chunkSize = $this->config->get("indexes.{$collection}.source.chunk_size", 1000);
        $fields = $this->config->get("indexes.{$collection}.fields", []);

        return new DatabaseSource($pdo, $table, $idColumn, $fields, $chunkSize);
    }

    private function getStorage(): StorageInterface
    {
        // Singleton per Client instance
        if (isset($this->storages['default'])) {
            return $this->storages['default'];
        }

        $type = $this->config->get('storage.type', 'sqlite');

        if ($type === 'mysql') {
            return $this->storages['default'] = new MysqlStorage(
                $this->config->get('storage.mysql_host', '127.0.0.1'),
                $this->config->get('storage.mysql_db', 'pelastic'),
                $this->config->get('storage.mysql_user', 'root'),
                $this->config->get('storage.mysql_pass', ''),
                $this->config->get('storage.mysql_charset', 'utf8mb4'),
                $this->config->get('storage.mysql_collation', 'utf8mb4_unicode_ci')
            );
        }

        // Default to SQLite
        $path = $this->config->get('storage.path', __DIR__ . '/index.sqlite');
        return $this->storages['default'] = new SqliteStorage($path);
    }
}
