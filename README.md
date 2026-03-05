# PElastic Search

A lightweight, pluggable, and dependency-free PHP library acting as an analog to Elasticsearch. It's designed to bring powerful full-text search capabilities to PHP applications without the need for installing Java or setting up complex Elasticsearch clusters.

## Features

- **Facade Client**: Access all features via a simple 1-line `Client` API.
- **Multiple Collections**: Index and search entirely different entities (e.g. `articles`, `restaurants`, `users`) in isolated indexes.
- **TF-IDF Scoring**: Uses the industry standard Term Frequency - Inverse Document Frequency algorithm to rank search results.
- **Pluggable Storage**: Store your inverted index locally in **SQLite** (perfect for single-server setups), or in a centralized **MySQL** database.
- **Delta Updates**: Sync individual records instantly without needing to rebuild the entire database index.
- **Fuzziness (Typo Tolerance)**: Supports searching with typos based on the Levenshtein distance.
- **Transliteration**: Built-in support for cross-alphabet matching. Search for "kompot", and it will find "компот" in Cyrillic texts.
- **Multi-field Filtering**: Combine full-text search with exact match filters (e.g., search for a dish only within a specific `restaurant_id`).

## Environment Check

Before using the library, ensure your server meets the requirements. You can run the included compatibility checker:

```bash
php check_env.php
```
Or open `check_env.php` in your browser.

## Installation

Install via Composer:

```bash
composer require alex/pelastic-search
```

## Configuration (`config.php`)

Create a configuration array for your storage and indexes. You can define multiple distinct collections.

```php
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
        // Connection config for the primary database where you read data from
        'dsn' => 'mysql:host=localhost;dbname=my_app;charset=utf8',
        'user' => 'root',
        'password' => 'secret',
        'charset' => 'utf8', 
    ],
    'indexes' => [
        // Collection 1: Articles
        'articles' => [
            'source' => [
                'table' => 'source_articles',
                'id_column' => 'id',
                'chunk_size' => 1000
            ],
            'fields' => ['title', 'content', 'restaurant_id'], // Fields to tokenize & store
            'return_field' => 'title', // Default field to return in results
            'fuzziness' => 1, // Max Levenshtein distance
            'transliterate' => true, // Enables matching cross-alphabet
        ],
        // Collection 2: Restaurants
        'restaurants' => [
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
```

## Usage & Examples

First, initialize the Facade client with your config:

```php
require __DIR__ . '/vendor/autoload.php';
use PElastic\Client;

$client = new Client(__DIR__ . '/config.php');
```

### 1. Batch Indexing a Collection
To build the initial inverted index, stream data from your source database into PElastic.
```php
// Rebuilds the whole 'articles' index from the source DB table
$indexedCount = $client->indexAll('articles');
echo "Indexed $indexedCount articles!";
```

### 2. Basic Search
```php
// Search the 'restaurants' collection for "Trattoria"
$results = $client->search('restaurants', 'Trattoria');

foreach ($results as $res) {
    echo "ID: " . $res['id'] . " | Score: " . $res['score'] . " | Name: " . $res['field_value'] . "\n";
}
```

### 3. Fuzziness (Typo Tolerance)
If your `config.php` has `fuzziness => 2` for the `restaurants` index, it will automatically handle typos.
```php
// Will still find "Trattoria" even with typos
$results = $client->search('restaurants', 'Tratoria'); 
$results = $client->search('restaurants', 'Tratorria'); 
```

### 4. Transliteration (Cross-alphabet)
If your `config.php` has `transliterate => true` for the `articles` index:
```php
// User types in Latin, but the document contains "Вкусный домашний компот"
$results = $client->search('articles', 'kompot'); 

// User types in Cyrillic but makes a typo ("кампот"), handled by Fuzziness + Transliteration
$results = $client->search('articles', 'кампот'); 
```

### 5. Multi-field Filtering (Full text + Exact Match)
Perfect for marketplaces. Search for a dish, but ONLY within a specific restaurant.
```php
// We search for "Pizza", but only within restaurant ID = 10
$filters = ['restaurant_id' => 10];
$results = $client->search('articles', 'Pizza', 10, $filters);

foreach ($results as $res) {
    echo "Found Dish: " . $res['field_value'];
    echo "Restaurant ID: " . $res['fields']['restaurant_id']; // Access other stored fields
}
```

### 6. Delta Indexing / Sync Single Document
When a user updates a post or a new product is added, you do *not* need to run `indexAll()`. Just sync the single document.
```php
// This will automatically delete the old terms for ID 4 and index the new ones
$client->syncDocument('articles', [
    'id' => 4,
    'title' => 'New Margherita Pizza 2026',
    'content' => 'Updated freshly baked pizza',
    'restaurant_id' => 10
]);
```

### 7. Delete Document
Remove a document and its search index postings immediately.
```php
$client->deleteDocument('articles', 4);
```

### 8. Full Rebuild / Reset
If your storage index ever becomes out of sync with your source database (e.g. documents were removed directly from the DB without calling `deleteDocument`), you can easily drop the old index and rebuild it from scratch.
```php
// Deletes old tables for the collection and re-indexes everything from Source
$client->rebuild('articles');

// Or just delete the index tables without analyzing the source
$client->clean('articles');
```

## Architecture Note: SQLite vs MySQL
- Use **SQLite** for maximum performance and read speed if your application runs on a single server.
- Use **MySQL** if your application is distributed across multiple instances (load balancers) and needs a centralized index.

## License
MIT License.
