<?php

namespace PElastic;

use PElastic\Source\DatabaseSource;
use PElastic\Storage\MysqlStorage;
use PElastic\Storage\SqliteStorage;
use PElastic\Storage\StorageInterface;

class Client
{
    private Config $config;

    /** @var array<string, StorageInterface> */
    private array $storages = [];

    /** @var array<string, Engine> Cached Engine instances per collection */
    private array $engines = [];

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
     * Completely clears out a collection from the storage (drops all collection tables).
     * Useful if the index format changed or the database is out of sync.
     */
    public function clean(string $collection): void
    {
        $storage = $this->getStorage();
        $storage->clear($collection);
        unset($this->engines[$collection]);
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
     * Search a specific collection.
     *
     * @param array $filters Exact, IN-list, or operator filters
     * @param array $options Optional per-query overrides (fuzziness, prefix_search, match_mode, keyboard_layout, query_charset, output_charset)
     */
    public function search(
        string $collection,
        string $query,
        int $limit = 10,
        array $filters = [],
        array $options = []
    ): array {
        $engine = $this->getEngine($collection);
        $returnField = $this->config->get("indexes.{$collection}.return_field", 'id');
        $fuzziness = $options['fuzziness'] ?? $this->config->get("indexes.{$collection}.fuzziness", 0);

        return $engine->search($query, $returnField, $limit, $fuzziness, $filters, $options);
    }

    /**
     * Syncs a single document (add/update) into the index directly without reading from Source DB.
     */
    public function syncDocument(string $collection, array|object $data): string|int
    {
        $engine = $this->getEngine($collection);
        $idColumn = $this->config->get("indexes.{$collection}.source.id_column", 'id');
        $fieldsToIndex = $this->config->get("indexes.{$collection}.fields", []);

        return $engine->syncDocument($data, $idColumn, $fieldsToIndex);
    }

    /**
     * Deletes a document from the index.
     */
    public function deleteDocument(string $collection, string|int $docId): void
    {
        $storage = $this->getStorage();
        $storage->initialize($collection);
        $storage->deleteDocument($collection, $docId);
    }

    /**
     * Returns basic statistics (document count and average token length) for a collection.
     *
     * @return array{total_docs: int, avg_length: float}
     */
    public function getStats(string $collection): array
    {
        $storage = $this->getStorage();
        $storage->initialize($collection);
        return $storage->getCollectionStats($collection);
    }

    private function getEngine(string $collection): Engine
    {
        if (isset($this->engines[$collection])) {
            return $this->engines[$collection];
        }

        $storage = $this->getStorage();
        $storage->initialize($collection);

        $index = new Index($storage, $collection);

        // Allow per-collection source.charset override, falling back to global source.charset
        $charset = $this->config->get(
            "indexes.{$collection}.source.charset",
            $this->config->get('source.charset', 'UTF-8')
        );
        $transliterate = (bool) $this->config->get("indexes.{$collection}.transliterate", false);

        $tokenizerOptions = [
            'strip_html' => $this->config->get("indexes.{$collection}.strip_html", $this->config->get('search.strip_html', true)),
            'fold_yo' => $this->config->get("indexes.{$collection}.fold_yo", $this->config->get('search.fold_yo', true)),
            'fold_diacritics' => $this->config->get("indexes.{$collection}.fold_diacritics", $this->config->get('search.fold_diacritics', false)),
            'min_token_length' => $this->config->get("indexes.{$collection}.min_token_length", $this->config->get('search.min_token_length', 2)),
            'max_token_length' => $this->config->get("indexes.{$collection}.max_token_length", $this->config->get('search.max_token_length', 64)),
            'stemming' => $this->config->get("indexes.{$collection}.stemming", $this->config->get('search.stemming', false)),
            'stopwords' => $this->config->get("indexes.{$collection}.stopwords", $this->config->get('search.stopwords', false)),
        ];

        $tokenizer = new Tokenizer((string) $charset, $transliterate, $tokenizerOptions);

        $engineOptions = [
            'bm25_k1' => $this->config->get("indexes.{$collection}.bm25_k1", $this->config->get('search.bm25_k1', 1.2)),
            'bm25_b' => $this->config->get("indexes.{$collection}.bm25_b", $this->config->get('search.bm25_b', 0.75)),
            'field_weights' => $this->config->get("indexes.{$collection}.field_weights", []),
            'prefix_search' => $this->config->get("indexes.{$collection}.prefix_search", $this->config->get('search.prefix_search', true)),
            'min_prefix_length' => $this->config->get("indexes.{$collection}.min_prefix_length", $this->config->get('search.min_prefix_length', 3)),
            'max_prefix_terms' => $this->config->get("indexes.{$collection}.max_prefix_terms", $this->config->get('search.max_prefix_terms', 25)),
            'keyboard_layout' => $this->config->get("indexes.{$collection}.keyboard_layout", $this->config->get('search.keyboard_layout', true)),
            'match_mode' => $this->config->get("indexes.{$collection}.match_mode", $this->config->get('search.match_mode', 'or')),
            'query_charset' => $this->config->get("indexes.{$collection}.query_charset", $this->config->get('search.query_charset', 'auto')),
            'output_charset' => $this->config->get("indexes.{$collection}.output_charset", $this->config->get('search.output_charset', 'UTF-8')),
            'batch_size' => $this->config->get("indexes.{$collection}.batch_size", $this->config->get('search.batch_size', 250)),
            'smart_utf8_source' => $this->config->get("indexes.{$collection}.source.smart_utf8", $this->config->get('source.smart_utf8', false)),
        ];

        return $this->engines[$collection] = new Engine($index, $tokenizer, $storage, $engineOptions);
    }

    private function getSource(string $collection): DatabaseSource
    {
        // Support per-collection source connection overrides, falling back to global source settings
        $dsn = $this->config->get("indexes.{$collection}.source.dsn", $this->config->get('source.dsn'));
        $user = $this->config->get("indexes.{$collection}.source.user", $this->config->get('source.user'));
        $pass = $this->config->get("indexes.{$collection}.source.password", $this->config->get('source.password'));
        $dbCharset = $this->config->get("indexes.{$collection}.source.db_charset", $this->config->get('source.db_charset'));

        $pdoOptions = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        if (is_string($dsn) && str_starts_with(strtolower($dsn), 'mysql:')) {
            $pdoOptions[\PDO::ATTR_EMULATE_PREPARES] = false;
        }

        $pdo = new \PDO((string) $dsn, $user, $pass, $pdoOptions);

        // Only enforce SET NAMES when explicitly configured via source.db_charset
        // (avoids corrupting legacy databases where latin1 columns hold raw cp1251 bytes)
        if (is_string($dbCharset) && trim($dbCharset) !== '') {
            $cleanCharset = preg_replace('/[^a-zA-Z0-9_]/', '', $dbCharset);
            if ($cleanCharset !== '' && str_starts_with(strtolower((string) $dsn), 'mysql:')) {
                $pdo->exec("SET NAMES {$cleanCharset}");
            }
        }

        $table = $this->config->get("indexes.{$collection}.source.table", $collection);
        $idColumn = $this->config->get("indexes.{$collection}.source.id_column", 'id');
        $chunkSize = (int) $this->config->get("indexes.{$collection}.source.chunk_size", 1000);
        $fields = $this->config->get("indexes.{$collection}.fields", []);
        $where = $this->config->get("indexes.{$collection}.source.where");

        return new DatabaseSource($pdo, $table, $idColumn, $fields, $chunkSize, is_string($where) ? $where : null);
    }

    private function getStorage(): StorageInterface
    {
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

        $path = $this->config->get('storage.path', __DIR__ . '/../pelastic_index.sqlite');
        return $this->storages['default'] = new SqliteStorage($path);
    }
}
