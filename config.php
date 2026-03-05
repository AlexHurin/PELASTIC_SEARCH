<?php

return [
    'storage' => [
        'type' => 'sqlite', // can be 'sqlite' or 'mysql'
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
        'charset' => 'utf8', // The charset of the source data (e.g. cp1251, latin1). If not utf8, PElastic will convert it.
    ],
    'indexes' => [
        // We can define multiple collections (indexes) here
        'articles' => [
            'source' => [
                // We could override global source settings here if needed, 
                // e.g. pointing to a different table
                'table' => 'source_articles',
                'id_column' => 'id',
                'chunk_size' => 1000
            ],
            'fields' => ['title', 'content', 'restaurant_id'], // which fields to index and store
            'return_field' => 'title', // default field to return in search results
            'fuzziness' => 1, // Max Levenshtein distance for fuzzy matching
            'transliterate' => true, // Enables matching cross-alphabet
        ],
        'restaurants' => [
            // Dummy example of a second collection
            'source' => [
                'table' => 'restaurants',
                'id_column' => 'id'
            ],
            'fields' => ['name', 'description'],
            'return_field' => 'name',
            'fuzziness' => 2,
            'transliterate' => false
        ]
    ]
];
