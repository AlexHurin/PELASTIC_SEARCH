# PElastic Search

A lightweight, pluggable, and dependency-free PHP library acting as an analog to Elasticsearch. It brings fast, relevant full-text search to PHP applications without needing Java or an external search cluster.

## Features

- **Facade Client**: Access all indexing and search features via a simple `Client` API.
- **Multiple Collections**: Index and search different entities (e.g. `articles`, `restaurants`, `users`) in isolated collections, with optional per-collection database sources and charsets.
- **Okapi BM25 Ranking + Field Weights**: Uses the industry-standard BM25 algorithm (with document length normalization, TF saturation, strictly positive IDF, multi-term coordination boost, and configurable `field_weights`).
- **High-Throughput Pluggable Storage**: Store inverted indexes locally in **SQLite** (WAL mode + batched multi-row inserts + B-tree term indexes) or in centralized **MySQL/MariaDB** (`utf8mb4` + `utf8mb4_bin` exact term keys + `VARCHAR(191)` compatibility).
- **Multibyte Fuzzy Search (Typo Tolerance)**: UTF-8 character-level **Damerau-Levenshtein** distance (accurately handles Cyrillic, Ukrainian, European diacritics, insertions, deletions, substitutions, and adjacent transpositions), supporting both integer distance and `'auto'` mode.
- **Prefix / Autocomplete Search**: Fast B-tree range prefix matching (`"комп"` finds `"компот"`, `"margh"` finds `"Margherita"`), automatically ranked below exact matches.
- **Smart Transliteration & Keyboard Layout Fallback**: Consistent phonetic Cyrillic (Russian/Ukrainian/Belarusian) ↔ Latin transliteration (`"shashlyk"` ↔ `"шашлык"`, `"borshch"` ↔ `"борщ"`, `"kompot"` ↔ `"компот"`) plus automatic keyboard-layout fallback (`"rjvgjn"` → `"компот"`, `"зшяяф"` → `"pizza"`).
- **Multi-Encoding Compatibility**: Full support for legacy and modern charsets (`UTF-8`, `utf8mb4`, `Windows-1251`/`cp1251`, `KOI8-R`, `KOI8-U`, `CP866`, `Windows-1252`/`latin1`, `ISO-8859-*`, `MacCyrillic`, `UTF-16`/`UTF-32` BOM, `Shift_JIS`, `GBK`, and `'auto'` detection), Unicode NFC normalization, and malformed UTF-8 repair.
- **Rich Text Analysis**: Safe HTML tag stripping & entity decoding, Russian `ё`/`е` folding, Ukrainian apostrophe & hyphenated compound handling, optional EN/RU/UK stemming, and optional stopwords.
- **Advanced Filtering**: Combine full-text search (or filter-only queries) with exact match, `IN`-list arrays, and comparison operators (`>=`, `<=`, `>`, `<`, `!=`, `contains`).
- **Delta Updates**: Sync or delete individual records atomically without rebuilding the entire index.

## Environment Check & Tests

Verify server requirements:

```bash
php check_env.php
```

Run the built-in test suite & benchmark:

```bash
php tests/run.php
```

## Installation

Install via Composer (Packagist):

```bash
composer require alexhurin/pelastic-search
```

Or install directly from GitHub via Composer VCS repository:

```bash
composer config repositories.pelastic vcs https://github.com/AlexHurin/PELASTIC_SEARCH.git
composer require alexhurin/pelastic-search:^1.0
```

## Configuration (`config.php`)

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
        'dsn' => 'mysql:host=localhost;dbname=my_app;charset=utf8mb4',
        'user' => 'root',
        'password' => 'secret',
        'charset' => 'utf8mb4', // Accepts utf8, utf8mb4, cp1251, windows-1251, koi8-r, koi8-u, cp866, latin1, utf-16, auto, etc.
        'smart_utf8' => false,  // Set true if legacy table mixes UTF-8 and non-UTF-8 rows
    ],
    'search' => [
        'query_charset' => 'auto',   // Accepts both UTF-8 and legacy source-charset queries
        'output_charset' => 'UTF-8', // Optional output conversion (e.g. 'cp1251')
        'prefix_search' => true,
        'keyboard_layout' => true,
        'strip_html' => true,
        'fold_yo' => true,
        'min_token_length' => 2,
    ],
    'indexes' => [
        'articles' => [
            'source' => [
                'table' => 'source_articles',
                'id_column' => 'id',
                'chunk_size' => 1000,
                // Optional per-collection overrides: 'dsn', 'user', 'password', 'charset', 'where'
            ],
            'fields' => ['title', 'content', 'restaurant_id'],
            'field_weights' => [
                'title' => 3.0,
                'content' => 1.0,
                'restaurant_id' => 0.0, // Store only (filterable, not tokenized)
            ],
            'return_field' => 'title',
            'fuzziness' => 'auto', // 0, 1, 2, or 'auto'
            'transliterate' => true,
            // Optional:
            // 'stemming' => 'auto',  // false | 'auto' | 'en' | 'ru' | 'uk'
            // 'stopwords' => 'auto', // false | 'auto' | ['en', 'ru', 'uk'] | custom list
            // 'match_mode' => 'or',  // 'or' | 'and'
        ],
    ],
];
```

## Encoding Compatibility Guide

PElastic internally stores all index terms and document metadata as clean, NFC-normalized **UTF-8** (`JSON_UNESCAPED_UNICODE`), while seamlessly interfacing with legacy databases and applications:

1. **Legacy Database Sources (`cp1251`, `koi8-r`, `koi8-u`, `cp866`, `latin1`/`Windows-1252`, `MacCyrillic`, `UTF-16`, `Shift_JIS`, `GBK`)**:
   - Set `'source' => ['charset' => 'cp1251']` (or per collection under `indexes.<name>.source.charset`).
   - All MySQL/IANA/Windows aliases (`utf8mb4`, `utf8mb3`, `win1251`, `cp1251_general_ci`, `ibm866`, `latin1`, etc.) are automatically normalized without throwing `ValueError`.
   - Stored document fields (`fields_json`) are converted to valid UTF-8 before JSON serialization, preventing silent `json_encode` failures.
2. **Mixed-Encoding Databases**:
   - If an older database contains both `Windows-1251` and `UTF-8` rows in the same table, set `'charset' => 'cp1251', 'smart_utf8' => true` (or `'charset' => 'auto'`).
3. **Legacy MySQL `latin1` Tables Storing Raw `cp1251` Bytes**:
   - Omit `source.db_charset` and omit `charset=...` from the MySQL DSN so MySQL sends raw bytes, then set `'source' => ['charset' => 'cp1251']` so PElastic converts them accurately without double-encoding.
4. **Query & Output Encodings**:
   - `'query_charset' => 'auto'` (default) handles UTF-8 queries AND raw legacy-charset queries on the same index automatically.
   - If a legacy application requires responses in `cp1251`, set `'output_charset' => 'cp1251'` globally or per search call.
5. **Unicode Edge Cases**:
   - Strips UTF-8/UTF-16/UTF-32 BOMs automatically.
   - Normalizes macOS/NFD decomposed Unicode (`и` + combining breve → `й`, `e` + acute → `é`) to NFC when `ext-intl` is enabled.
   - Repairs truncated/invalid UTF-8 byte sequences so regex tokenization and JSON storage never silently drop documents.

## Usage & Examples

```php
require __DIR__ . '/vendor/autoload.php';
use PElastic\Client;

$client = new Client(__DIR__ . '/config.php');
```

### 1. Indexing & Rebuilding

```php
// Batch index collection from source DB (uses keyset pagination + batched inserts)
$indexedCount = $client->indexAll('articles');

// Clean and rebuild from scratch
$indexedCount = $client->rebuild('articles');

// Inspect stats
$stats = $client->getStats('articles'); // ['total_docs' => ..., 'avg_length' => ...]
```

### 2. Search, Prefix, Fuzziness, Transliteration & Layout Fallback

```php
// Basic BM25 search
$results = $client->search('restaurants', 'Trattoria');

// Prefix / autocomplete search
$results = $client->search('articles', 'комп');

// Cross-alphabet transliteration & typo tolerance
$results = $client->search('articles', 'shashlyk'); // finds "шашлык"
$results = $client->search('articles', 'кампот');   // finds "компот"

// Wrong keyboard layout automatic fallback
$results = $client->search('articles', 'rjvgjn');   // finds "компот"

// Per-query options override
$results = $client->search('articles', 'pizza margherita', 10, [], [
    'match_mode' => 'and',
    'fuzziness' => 'auto',
    'output_charset' => 'UTF-8',
]);
```

### 3. Multi-field & Operator Filtering

```php
// Exact match
$results = $client->search('articles', 'Pizza', 10, ['restaurant_id' => 10]);

// IN-list & numeric range filters
$results = $client->search('articles', 'Pizza', 10, [
    'restaurant_id' => [10, 20],
    'price' => ['>=' => 100, '<=' => 350],
]);

// Filter-only query (empty search string)
$results = $client->search('articles', '', 20, ['restaurant_id' => 10]);
```

### 4. Delta Sync & Delete

```php
// Atomically update or insert a single document
$client->syncDocument('articles', [
    'id' => 4,
    'title' => 'New Margherita Pizza 2026',
    'content' => 'Updated freshly baked pizza',
    'restaurant_id' => 10,
]);

// Remove a document and its postings
$client->deleteDocument('articles', 4);
```

## Architecture Note: SQLite vs MySQL

- Use **SQLite** (WAL mode) for maximum throughput and sub-millisecond search latency on single-server deployments.
- Use **MySQL/MariaDB** when multiple application servers need a shared, centralized search index.

## License

MIT License.
