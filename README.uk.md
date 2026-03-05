# PElastic Search

Легка бібліотека для PHP без сторонніх залежностей, що працює як аналог Elasticsearch. Вона створена для того, щоб надати PHP-застосункам потужні можливості повнотекстового пошуку без необхідності встановлювати Java або налаштовувати складні кластери Elasticsearch.

## Можливості

- **Фасад Client**: Доступ до всіх функцій через простий API (в 1 рядок).
- **Множинні Колекції (Індекси)**: Індексуйте та шукайте абсолютно різні сутності (напр. `articles`, `restaurants`, `users`) в ізольованих індексах.
- **Ранжування TF-IDF**: Використовує галузевий стандарт алгоритму Term Frequency - Inverse Document Frequency.
- **Змінні сховища (Pluggable Storage)**: Зберігайте ваш інвертований індекс у локальному файлі **SQLite** (ідеально для односерверних проєктів) або в **MySQL**.
- **Дельта-Оновлення (Delta Updates)**: Синхронізуйте окремі записи миттєво без необхідності перезбирання всієї бази.
- **Нечіткий пошук (Fuzziness/Typo Tolerance)**: Підтримує пошук з одруками на основі відстані Левенштейна.
- **Транслітерація**: Вбудована підтримка крос-алфавітного пошуку. Знайде "компот", якщо користувач введе "kompot".
- **Багатопольова фільтрація**: Комбінуйте повнотекстовий пошук із точними фільтрами (наприклад, шукати страву тільки в межах певного `restaurant_id`).

## Перевірка середовища

Перед використанням переконайтеся, що ваш сервер відповідає вимогам. Ви можете запустити вбудований скрипт перевірки:

```bash
php check_env.php
```
Або відкрийте файл `check_env.php` у вашому браузері.

## Встановлення

Встановіть через Composer:

```bash
composer require alex/pelastic-search
```

## Конфігурація (`config.php`)

Створіть масив налаштувань. Ви можете додавати безліч різних колекцій.

```php
<?php
return [
    'storage' => [
        'type' => 'sqlite', // 'sqlite' або 'mysql'
        // Для SQLite:
        'path' => __DIR__ . '/pelastic_index.sqlite',
        // Для MySQL:
        'mysql_host' => '127.0.0.1',
        'mysql_db' => 'pelastic',
        'mysql_user' => 'root',
        'mysql_pass' => '',
        'mysql_charset' => 'utf8mb4',
        'mysql_collation' => 'utf8mb4_unicode_ci',
    ],
    'source' => [
        // Дані для підключення до робочої Бази Даних, яку ми будемо індексувати
        'dsn' => 'mysql:host=localhost;dbname=my_app;charset=utf8',
        'user' => 'root',
        'password' => 'secret',
        'charset' => 'utf8', 
    ],
    'indexes' => [
        // Колекція 1: Статті (Страви)
        'articles' => [
            'source' => [
                'table' => 'source_articles',
                'id_column' => 'id',
                'chunk_size' => 1000
            ],
            'fields' => ['title', 'content', 'restaurant_id'], // Поля для токенізації
            'return_field' => 'title', // Поле яке буде повернуто за замовчуванням
            'fuzziness' => 1, // Макс. кількість одруківок
            'transliterate' => true, // Крос-алфавітний пошук
        ],
        // Колекція 2: Ресторани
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

## Використання та Приклади

Спершу ініціалізуйте Фасад вашим файлом конфігурації:

```php
require __DIR__ . '/vendor/autoload.php';
use PElastic\Client;

$client = new Client(__DIR__ . '/config.php');
```

### 1. Повна Індексація Колекції
Створення інвертованого індексу з нуля на основі таблиці у вашій БД.
```php
// Індексація записів з таблиці, вказаної у конфігурації 'articles'
$indexedCount = $client->indexAll('articles');
echo "Проіндексовано $indexedCount статей!";
```

### 2. Базовий Пошук
```php
// Шукаємо в колекції 'restaurants' слово "Траторія"
$results = $client->search('restaurants', 'Trattoria');

foreach ($results as $res) {
    echo "ID: " . $res['id'] . " | Score: " . $res['score'] . " | Назва: " . $res['field_value'] . "\n";
}
```

### 3. Опечатки (Fuzziness)
Якщо у `config.php` вказано `fuzziness => 2` для колекції, воно автоматично пробачатиме помилки.
```php
// Система все одно знайде "Trattoria"
$results = $client->search('restaurants', 'Tratoria'); 
$results = $client->search('restaurants', 'Tratorria'); 
```

### 4. Транслітерація
Корисно, якщо користувач забув перемкнути розкладку, або пише слова транслітом:
```php
// Знайде "Вкусный домашний компот"
$results = $client->search('articles', 'kompot'); 

// Користувач зробив опечатку ("кампот") - спрацює Fuzziness (1) + Transliteration
$results = $client->search('articles', 'кампот'); 
```

### 5. Комбінований Пошук (Текст + Точний Фільтр)
Ідеальне рішення для Маркетплейсів. Шукаємо страву, але ТІЛЬКИ в межах конкретного ресторану.
```php
// Шукаємо "Pizza", де restaurant_id дорівнює 10
$filters = ['restaurant_id' => 10];
$results = $client->search('articles', 'Pizza', 10, $filters);

foreach ($results as $res) {
    echo "Страва: " . $res['field_value'];
    echo "ID Ресторану: " . $res['fields']['restaurant_id']; // Можна звертатись до збережених метаданих
}
```

### 6. Дельта-Оновлення (Синхронізація одного запису)
Коли редактор оновлює товар в адмінці, вам **не треба** запускати `indexAll()`. Викличте дельта-оновлення!
```php
// Видалить старі індекси для ID 4 і закине нові
$client->syncDocument('articles', [
    'id' => 4,
    'title' => 'Нова Піца Маргарита 2026',
    'content' => 'Свіжоспечена!',
    'restaurant_id' => 10
]);
```

### 7. Видалення запису
Очищення індексу від видаленого з сайту товару.
```php
$client->deleteDocument('articles', 4);
```

### 8. Повна Перезабудова (Rebuild)
Якщо ваш пошуковий індекс колись розсинхронізується з основною базою даних (наприклад, товари були видалені безпосередньо з БД без виклику `deleteDocument`), ви можете легко видалити старий індекс і зібрати його з нуля.
```php
// Видаляє старі таблиці колекції та заново індексує все з Source БД
$client->rebuild('articles');

// Або просто видалити індексні таблиці повністю
$client->clean('articles');
```

## Архітектурна примітка: SQLite vs MySQL
- Використовуйте **SQLite** для максимальної продуктивності та швидкості читання, якщо ваш застосунок працює на одному сервері.
- Використовуйте **MySQL**, якщо ваш застосунок розподілений між кількома серверами (load balancers) і потребує єдиного загального індексу.

## Ліцензія
MIT License.
