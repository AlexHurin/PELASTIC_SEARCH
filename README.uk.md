# PElastic Search

Легка бібліотека для PHP без сторонніх залежностей, що працює як аналог Elasticsearch. Вона забезпечує швидкий та релевантний повнотекстовий пошук у PHP-застосунках без необхідності встановлювати Java або налаштовувати окремий пошуковий кластер.

## Можливості

- **Фасад Client**: Простий API для індексації, пошуку, дельта-оновлень і статистики колекцій.
- **Множинні Колекції (Індекси)**: Ізольовані колекції (`articles`, `restaurants`, `users`) із можливістю перевизначати підключення та кодування джерела для кожної колекції.
- **Ранжування Okapi BM25 + Ваги полів**: Галузевий стандарт BM25 (нормалізація за довжиною документа, насичення TF, завжди додатний IDF, координаційний буст для багатослівних запитів та налаштовувані `field_weights`).
- **Високопродуктивні сховища (SQLite / MySQL)**: **SQLite** у режимі WAL із пакетними багаторядковими вставками та B-tree індексами або централізований **MySQL/MariaDB** (`utf8mb4` + `utf8mb4_bin` для точних ключів термів і `VARCHAR(191)` для сумісності з усіма версіями MySQL/MariaDB).
- **Багатобайтовий нечіткий пошук (Fuzziness)**: Посимвольна UTF-8 відстань **Дамерау–Левенштейна** (коректно обробляє кирилицю, українську, діакритику, вставки, видалення, заміни та перестановки сусідніх літер) з підтримкою числової відстані та режиму `'auto'`.
- **Префіксний пошук (Автодоповнення)**: Швидкий пошук за префіксом по B-tree індексу (`"комп"` знаходить `"компот"`, `"margh"` — `"Margherita"`), із нижчою вагою, ніж точний збіг.
- **Фонетична транслітерація та виправлення розкладки**: Узгоджена кирилично-латинська транслітерація для української та російської (`"shashlyk"` ↔ `"шашлык"`, `"borshch"` ↔ `"борщ"`, `"kompot"` ↔ `"компот"`) плюс автоматичний fallback при помилковій розкладці клавіатури (`"rjvgjn"` → `"компот"`, `"зшяяф"` → `"pizza"`).
- **Сумісність із різними кодуваннями**: Повна підтримка `UTF-8`, `utf8mb4`, `Windows-1251`/`cp1251`, `KOI8-R`, `KOI8-U`, `CP866`, `Windows-1252`/`latin1`, `ISO-8859-*`, `MacCyrillic`, `UTF-16`/`UTF-32` BOM, `Shift_JIS`, `GBK` і режиму `'auto'`, нормалізація Unicode NFC та відновлення пошкоджених UTF-8 байтів.
- **Аналіз тексту**: Безпечне очищення HTML-тегів і декодування HTML-сутностей, еквівалентність `ё`/`е`, обробка українського апострофа (`м'ясо` ↔ `мясо`) і слів через дефіс (`wi-fi` ↔ `wifi`), опційний стемінг (EN/RU/UK) та стоп-слова.
- **Розширена фільтрація**: Точні збіги, масиви `IN`, оператори порівняння (`>=`, `<=`, `>`, `<`, `!=`, `contains`) та фільтрація без текстового запиту.
- **Дельта-оновлення**: Атомарне оновлення або видалення окремих записів без перезбирання всього індексу.

## Перевірка середовища та тести

Перевірка сумісності сервера:

```bash
php check_env.php
```

Запуск набору автоматичних тестів і бенчмарку:

```bash
php tests/run.php
```

## Встановлення

Встановіть через Composer (Packagist):

```bash
composer require alexhurin/pelastic-search
```

Або напряму з GitHub через Composer VCS-репозиторій:

```bash
composer config repositories.pelastic vcs https://github.com/AlexHurin/PELASTIC_SEARCH.git
composer require alexhurin/pelastic-search:^1.0
```

## Конфігурація (`config.php`)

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
        'dsn' => 'mysql:host=localhost;dbname=my_app;charset=utf8mb4',
        'user' => 'root',
        'password' => 'secret',
        'charset' => 'utf8mb4', // Підтримує utf8, utf8mb4, cp1251, windows-1251, koi8-r, koi8-u, cp866, latin1, utf-16, auto тощо
        'smart_utf8' => false,  // true для legacy-таблиць, де змішані UTF-8 та старі кодування
    ],
    'search' => [
        'query_charset' => 'auto',   // Автоматично приймає і UTF-8, і запити в кодуванні джерела
        'output_charset' => 'UTF-8', // Опційна конвертація результатів (напр. 'cp1251')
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
                // Опційні перевизначення на рівні колекції: 'dsn', 'user', 'password', 'charset', 'where'
            ],
            'fields' => ['title', 'content', 'restaurant_id'],
            'field_weights' => [
                'title' => 3.0,
                'content' => 1.0,
                'restaurant_id' => 0.0, // Зберігати для фільтрів без повнотекстової індексації
            ],
            'return_field' => 'title',
            'fuzziness' => 'auto', // 0, 1, 2 або 'auto'
            'transliterate' => true,
            // Опційно:
            // 'stemming' => 'auto',  // false | 'auto' | 'en' | 'ru' | 'uk'
            // 'stopwords' => 'auto', // false | 'auto' | ['en', 'ru', 'uk'] | власний масив
            // 'match_mode' => 'or',  // 'or' | 'and'
        ],
    ],
];
```

## Сумісність із кодуваннями

Усередині індексу PElastic зберігає всі терми та поля документів у чистому NFC-нормалізованому **UTF-8** (`JSON_UNESCAPED_UNICODE`), водночас прозоро працюючи зі старими базами та сайтами:

1. **Legacy-джерела (`cp1251`, `koi8-r`, `koi8-u`, `cp866`, `latin1`/`Windows-1252`, `MacCyrillic`, `UTF-16`, `Shift_JIS`, `GBK`)**:
   - Вкажіть `'source' => ['charset' => 'cp1251']` (або окремо в `indexes.<name>.source.charset`).
   - Усі аліаси MySQL/IANA/Windows (`utf8mb4`, `utf8mb3`, `win1251`, `cp1251_general_ci`, `ibm866`, `latin1` тощо) нормалізуються автоматично без помилок `ValueError`.
   - Поля документа (`fields_json`) конвертуються в коректний UTF-8 перед серіалізацією в JSON, що унеможливлює тихі збої `json_encode`.
2. **Бази зі змішаним кодуванням**:
   - Якщо в одній таблиці є як старі рядки у `Windows-1251`, так і нові в `UTF-8`, вкажіть `'charset' => 'cp1251', 'smart_utf8' => true` або `'charset' => 'auto'`.
3. **Старі MySQL-таблиці `latin1` із сирими байтами `cp1251`**:
   - Не вказуйте `source.db_charset` і `charset=...` у DSN, щоб MySQL віддавав байти без перекодування, а в `source.charset` вкажіть `'cp1251'` — PElastic виконає коректну одноразову конвертацію без подвійного перекодування.
4. **Кодування запиту та відповіді**:
   - `'query_charset' => 'auto'` (за замовчуванням) автоматично коректно обробляє і UTF-8 запити, і сирі запити в кодуванні джерела (`cp1251` тощо).
   - Якщо ваш сайт працює в `cp1251`, вкажіть `'output_charset' => 'cp1251'` глобально або у параметрах виклику `search()`.
5. **Граничні випадки Unicode**:
   - Автоматичне розпізнавання та видалення BOM (`UTF-8`, `UTF-16LE/BE`, `UTF-32LE/BE`).
   - Нормалізація Unicode NFD → NFC (виправляє розкладені символи macOS на кшталт `й`, `ї`, `ё`, `é`, коли встановлено `ext-intl`).
   - Санітизація битих/обрізаних UTF-8 послідовностей, щоб регулярні вирази та JSON ніколи не втрачали документи.

## Використання та Приклади

```php
require __DIR__ . '/vendor/autoload.php';
use PElastic\Client;

$client = new Client(__DIR__ . '/config.php');
```

### 1. Індексація та перезабудова

```php
// Пакетна індексація з БД (keyset pagination + multi-row inserts)
$indexedCount = $client->indexAll('articles');

// Повне очищення та переіндексація
$indexedCount = $client->rebuild('articles');

// Статистика колекції
$stats = $client->getStats('articles'); // ['total_docs' => ..., 'avg_length' => ...]
```

### 2. Пошук, префікси, опечатки, транслітерація та розкладка

```php
// Базовий пошук BM25
$results = $client->search('restaurants', 'Trattoria');

// Префіксний пошук (автодоповнення)
$results = $client->search('articles', 'комп');

// Крос-алфавітний пошук і нечіткий пошук
$results = $client->search('articles', 'shashlyk'); // знайде "шашлык"
$results = $client->search('articles', 'кампот');   // знайде "компот"

// Автовиправлення розкладки клавіатури
$results = $client->search('articles', 'rjvgjn');   // знайде "компот"

// Перевизначення опцій для конкретного запиту
$results = $client->search('articles', 'pizza margherita', 10, [], [
    'match_mode' => 'and',
    'fuzziness' => 'auto',
    'output_charset' => 'UTF-8',
]);
```

### 3. Багатопольова та діапазонна фільтрація

```php
// Точний фільтр
$results = $client->search('articles', 'Pizza', 10, ['restaurant_id' => 10]);

// IN-список та діапазон значень
$results = $client->search('articles', 'Pizza', 10, [
    'restaurant_id' => [10, 20],
    'price' => ['>=' => 100, '<=' => 350],
]);

// Пошук лише за фільтрами (порожній текстовий запит)
$results = $client->search('articles', '', 20, ['restaurant_id' => 10]);
```

### 4. Дельта-оновлення та видалення

```php
// Атомарне додавання або оновлення одного документа
$client->syncDocument('articles', [
    'id' => 4,
    'title' => 'Нова Піца Маргарита 2026',
    'content' => 'Свіжоспечена піца',
    'restaurant_id' => 10,
]);

// Видалення документа та його постінгів
$client->deleteDocument('articles', 4);
```

## Архітектурна примітка: SQLite vs MySQL

- Використовуйте **SQLite** (режим WAL) для максимальної швидкодії на односерверних проєктах.
- Використовуйте **MySQL/MariaDB**, якщо застосунок розподілений між кількома серверами й потребує спільного індексу.

## Ліцензія

MIT License.
