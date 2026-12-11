<?php

return [
    'storage' => [
        'type' => 'sqlite', // 'sqlite' or 'mysql'
        // For SQLite:
        'path' => __DIR__ . '/pelastic_index.sqlite',
        // For MySQL:
        'mysql_host' => '127.0.0.1',
        'mysql_db' => 'pelastic',
        'mysql_user' => 'root',
        'mysql_pass' => '',
        'mysql_charset' => 'utf8mb4',
        'mysql_collation' => 'utf8mb4_unicode_ci',
    ],
    'source' => [
        // Connection config for the source database you want to index
        'dsn' => 'sqlite:' . __DIR__ . '/dummy_source.sqlite',
        'user' => '',
        'password' => '',
        // Source data charset: 'utf8mb4', 'UTF-8', 'cp1251', 'koi8-r', 'koi8-u', 'cp866', 'latin1', 'utf-16', 'auto', etc.
        'charset' => 'utf8',
        // Optional: set true for legacy DBs mixing UTF-8 and legacy encodings (e.g. cp1251 + utf8 rows in one table)
        'smart_utf8' => false,
        // Optional: explicitly issue MySQL `SET NAMES <db_charset>` on the source connection
        // Leave empty/omitted if your legacy latin1 table stores raw cp1251 bytes!
        // 'db_charset' => 'utf8mb4',
    ],
    // Global search & analyzer defaults (all can be overridden per collection under 'indexes')
    'search' => [
        'query_charset' => 'auto',   // 'auto' accepts both UTF-8 and source-charset queries seamlessly
        'output_charset' => 'UTF-8', // Convert returned field_value & fields if your app expects cp1251, etc.
        'prefix_search' => true,     // Autocomplete / partial word matching
        'keyboard_layout' => true,   // Auto-fallback for wrong keyboard layout (e.g. "rjvgjn" -> "компот")
        'strip_html' => true,        // Strip HTML tags & decode HTML entities before indexing
        'fold_yo' => true,           // Treat Russian 'ё' and 'е' as equivalent
        'min_token_length' => 2,     // Allows 2-char terms like "go", "ai", "5g", "ui"
        'bm25_k1' => 1.2,
        'bm25_b' => 0.75,
        'batch_size' => 250,
    ],
    'indexes' => [
        // Collection 1: Articles
        'articles' => [
            'source' => [
                // Per-collection overrides (dsn, user, password, charset, where) are supported here
                'table' => 'source_articles',
                'id_column' => 'id',
                'chunk_size' => 1000,
            ],
            'fields' => ['title', 'content', 'restaurant_id'], // Fields to store & index
            'field_weights' => [
                'title' => 3.0,          // Matches in title rank higher than content
                'content' => 1.0,
                'restaurant_id' => 0.0,  // 0.0 = store for filtering/display only, do not full-text index
            ],
            'return_field' => 'title',   // Default field to return in search results
            'fuzziness' => 1,            // Max edit distance (0, 1, 2) or 'auto'
            'transliterate' => true,     // Enables cross-alphabet matching (Cyrillic <-> Latin)
            // Optional per-collection analyzer features:
            // 'stemming' => 'auto',     // false | 'auto' | 'en' | 'ru' | 'uk'
            // 'stopwords' => 'auto',    // false | 'auto' | ['en', 'ru', 'uk'] | custom word array
            // 'match_mode' => 'or',     // 'or' (default, with coordination boost) | 'and'
        ],
        // Collection 2: Restaurants
        'restaurants' => [
            'source' => [
                'table' => 'restaurants',
                'id_column' => 'id',
            ],
            'fields' => ['name', 'description'],
            'field_weights' => [
                'name' => 3.0,
                'description' => 1.0,
            ],
            'return_field' => 'name',
            'fuzziness' => 2,
            'transliterate' => false,
        ],
    ],
];
