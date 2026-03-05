<?php

require __DIR__ . '/vendor/autoload.php';

use PElastic\Client;

// 1. Initialize the Facade with the config file path
$client = new Client(__DIR__ . '/config.php');

// Create a dummy source database for testing
$config = require __DIR__ . '/config.php';
$sourcePdo = new \PDO('sqlite:' . __DIR__ . '/dummy_source.sqlite');
$sourcePdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

// Mock DB schema for "articles" and "restaurants"
$sourcePdo->exec("CREATE TABLE IF NOT EXISTS source_articles (id INTEGER PRIMARY KEY, title TEXT, content TEXT, restaurant_id INTEGER)");
$sourcePdo->exec("CREATE TABLE IF NOT EXISTS restaurants (id INTEGER PRIMARY KEY, name TEXT, description TEXT)");

$sourcePdo->exec("DELETE FROM source_articles");
$sourcePdo->exec("DELETE FROM restaurants");

$sourcePdo->exec("INSERT INTO restaurants (id, name, description) VALUES (10, 'Trattoria', 'Best Italian pizza and pasta')");
$sourcePdo->exec("INSERT INTO restaurants (id, name, description) VALUES (99, 'Kyiv Food', 'Вкусный домашний борщ и компот')");

$sourcePdo->exec("INSERT INTO source_articles (id, title, content, restaurant_id) VALUES (1, 'Pizza Margherita', 'Classic tomato and cheese pizza.', 10)");
$sourcePdo->exec("INSERT INTO source_articles (id, title, content, restaurant_id) VALUES (2, 'Рецепт напитка', 'Вкусный домашний компот из яблок и ягод.', 99)");
$sourcePdo->exec("INSERT INTO source_articles (id, title, content, restaurant_id) VALUES (3, 'Borscht', 'Traditional ukrainian soup.', 99)");


echo "Starting batch indexing using the new Client Facade...\n";
$startTime = microtime(true);

// 2. Index the entire collections in ONE line each!
// $client->indexAll('collection_name', $sync = true/false)
$indexedArticles = $client->indexAll('articles', false); // standard build
$indexedRestaurants = $client->indexAll('restaurants', false); // standard build

$duration = microtime(true) - $startTime;
echo "Indexed $indexedArticles articles and $indexedRestaurants restaurants in " . round($duration, 4) . " seconds.\n\n";

// 3. Simple Search Interface

echo "--- Searching in 'restaurants' index (Fuzziness: 2, No Transliterator) ---\n";
$results = $client->search('restaurants', 'pitza'); // Typo for pizza
foreach ($results as $res) {
    printf(" - ID: %s | Score: %.4f | Name: %s\n", $res['id'], $res['score'], $res['field_value']);
}
echo "\n";


echo "--- Searching in 'articles' index (Fuzziness: 1, Transliterator: ON) ---\n";

echo "Query: 'kompot' (without filters)\n";
$results = $client->search('articles', 'kompot');
foreach ($results as $res) {
    printf(" - ID: %s | Score: %.4f | Title: %s (RestID: %s)\n", $res['id'], $res['score'], $res['field_value'], $res['fields']['restaurant_id']);
}
echo "\n";

echo "Query: 'компот' (Filter: restaurant_id = 99)\n";
$results = $client->search('articles', 'компот', 10, ['restaurant_id' => 99]);
foreach ($results as $res) {
    printf(" - ID: %s | Score: %.4f | Title: %s (RestID: %s)\n", $res['id'], $res['score'], $res['field_value'], $res['fields']['restaurant_id']);
}
echo "\n";


// 4. Test Delta Updates functionality
echo "--- Testing Delta Sync ---\n";
echo "Adding a new dish directly to engine without rebuilding whole DB...\n";

// Just pass row data to syncDocument
$client->syncDocument('articles', [
    'id' => 4,
    'title' => 'New Kompot 2026',
    'content' => 'Updated freshly brewed sweet kompot beverage',
    'restaurant_id' => 10
]);

echo "Query: 'kompot' after syncing new document\n";
$results = $client->search('articles', 'kompot');
foreach ($results as $res) {
    printf(" - ID: %s | Score: %.4f | Title: %s (RestID: %s)\n", $res['id'], $res['score'], $res['field_value'], $res['fields']['restaurant_id']);
}
echo "\n";
