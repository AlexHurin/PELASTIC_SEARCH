<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PElastic\Analyzer\Stemmer;
use PElastic\Client;
use PElastic\Encoding\EncodingConverter;
use PElastic\Engine;
use PElastic\Index;
use PElastic\Search\FuzzyMatcher;
use PElastic\Source\SourceInterface;
use PElastic\Storage\SqliteStorage;
use PElastic\Tokenizer;
use PElastic\Transliterator;

$passed = 0;
$failed = 0;
$failures = [];

function assertTrue(bool $condition, string $message): void
{
    global $passed, $failed, $failures;
    if ($condition) {
        $passed++;
    } else {
        $failed++;
        $failures[] = $message;
        echo "  [FAIL] {$message}\n";
    }
}

function assertEquals(mixed $expected, mixed $actual, string $message): void
{
    assertTrue(
        $expected === $actual,
        "{$message} (expected: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ", actual: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . ")"
    );
}

function tempDbPath(string $name): string
{
    $dir = sys_get_temp_dir() . '/pelastic_tests_' . getmypid();
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $path = $dir . '/' . $name . '.sqlite';
    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
    return $path;
}

function cleanupTempDir(): void
{
    $dir = sys_get_temp_dir() . '/pelastic_tests_' . getmypid();
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}

register_shutdown_function('cleanupTempDir');

echo "=== 1. Encoding Compatibility Tests ===\n";

// 1.1 Alias normalization
assertEquals('UTF-8', EncodingConverter::normalizeEncoding('utf8'), 'Normalize utf8');
assertEquals('UTF-8', EncodingConverter::normalizeEncoding('utf8mb4'), 'Normalize utf8mb4');
assertEquals('UTF-8', EncodingConverter::normalizeEncoding('utf8mb3'), 'Normalize utf8mb3');
assertEquals('UTF-8', EncodingConverter::normalizeEncoding('utf8mb4_unicode_ci'), 'Normalize utf8mb4 collation');
assertEquals('Windows-1251', EncodingConverter::normalizeEncoding('cp1251'), 'Normalize cp1251');
assertEquals('Windows-1251', EncodingConverter::normalizeEncoding('win1251'), 'Normalize win1251');
assertEquals('Windows-1251', EncodingConverter::normalizeEncoding('cp1251_general_ci'), 'Normalize cp1251 collation');
assertEquals('Windows-1252', EncodingConverter::normalizeEncoding('latin1'), 'Normalize latin1 -> Windows-1252');
assertEquals('KOI8-R', EncodingConverter::normalizeEncoding('koi8r'), 'Normalize koi8r');
assertEquals('KOI8-U', EncodingConverter::normalizeEncoding('koi8-u'), 'Normalize koi8-u');
assertEquals('CP866', EncodingConverter::normalizeEncoding('ibm866'), 'Normalize ibm866');
assertEquals('MACCYRILLIC', EncodingConverter::normalizeEncoding('x-mac-cyrillic'), 'Normalize x-mac-cyrillic');

// 1.2 Conversion from diverse encodings to UTF-8
$ruSample = 'Вкусный домашний компот и свежий борщ';
$ukSample = 'Київ, Україна: смачна їжа, кав\'ярня та Європа';
$euSample = 'Café München naïve €100 — crème brûlée';

foreach (['Windows-1251', 'KOI8-R', 'CP866', 'ISO-8859-5'] as $enc) {
    $raw = mb_convert_encoding($ruSample, $enc, 'UTF-8');
    assertEquals($ruSample, EncodingConverter::toUtf8($raw, $enc), "Convert {$enc} -> UTF-8");
}

// Ukrainian in Windows-1251 and KOI8-U
foreach (['Windows-1251', 'KOI8-U'] as $enc) {
    $raw = mb_convert_encoding($ukSample, $enc, 'UTF-8');
    assertEquals($ukSample, EncodingConverter::toUtf8($raw, $enc), "Convert Ukrainian {$enc} -> UTF-8");
}

// Western European Windows-1252 (MySQL latin1)
$rawWin1252 = mb_convert_encoding($euSample, 'Windows-1252', 'UTF-8');
assertEquals($euSample, EncodingConverter::toUtf8($rawWin1252, 'latin1'), 'Convert latin1 (Windows-1252) with € and — -> UTF-8');

// MacCyrillic via iconv fallback
if (function_exists('iconv')) {
    $rawMac = @iconv('UTF-8', 'MACCYRILLIC', $ruSample);
    if ($rawMac !== false) {
        assertEquals($ruSample, EncodingConverter::toUtf8($rawMac, 'maccyrillic'), 'Convert MACCYRILLIC via iconv -> UTF-8');
    }
}

// BOM handling (UTF-8, UTF-16LE, UTF-16BE, UTF-32LE, UTF-32BE, and BOM-less UTF-16LE)
assertEquals($ruSample, EncodingConverter::toUtf8("\xEF\xBB\xBF" . $ruSample, 'UTF-8'), 'Strip UTF-8 BOM');
assertEquals($ruSample, EncodingConverter::toUtf8("\xFF\xFE" . mb_convert_encoding($ruSample, 'UTF-16LE', 'UTF-8'), 'UTF-8'), 'Auto-decode UTF-16LE BOM');
assertEquals($ruSample, EncodingConverter::toUtf8("\xFE\xFF" . mb_convert_encoding($ruSample, 'UTF-16BE', 'UTF-8'), 'UTF-8'), 'Auto-decode UTF-16BE BOM');
assertEquals($ruSample, EncodingConverter::toUtf8("\xFF\xFE\x00\x00" . mb_convert_encoding($ruSample, 'UTF-32LE', 'UTF-8'), 'UTF-8'), 'Auto-decode UTF-32LE BOM');
assertEquals('Hello World', EncodingConverter::toUtf8(mb_convert_encoding('Hello World', 'UTF-16LE', 'UTF-8'), 'auto'), 'Auto-decode BOM-less UTF-16LE');

// Auto-detection across 8-bit Cyrillic & Western European encodings
assertEquals($ruSample, EncodingConverter::toUtf8(mb_convert_encoding($ruSample, 'Windows-1251', 'UTF-8'), 'auto'), 'Auto-detect Windows-1251');
assertEquals($ruSample, EncodingConverter::toUtf8(mb_convert_encoding($ruSample, 'KOI8-R', 'UTF-8'), 'auto'), 'Auto-detect KOI8-R');
assertEquals($ruSample, EncodingConverter::toUtf8(mb_convert_encoding($ruSample, 'CP866', 'UTF-8'), 'auto'), 'Auto-detect CP866');
assertEquals('café', EncodingConverter::toUtf8(mb_convert_encoding('café', 'Windows-1252', 'UTF-8'), 'auto'), 'Auto-detect short Windows-1252 "café" without misreading as CP1251');
assertEquals('München', EncodingConverter::toUtf8(mb_convert_encoding('München', 'Windows-1252', 'UTF-8'), 'auto'), 'Auto-detect short Windows-1252 "München"');

// Mixed-encoding legacy DB (CP1251 + UTF-8 + KOI8-R rows in the same table with charset => auto)
$mixedSourceDb = tempDbPath('source_mixed');
$mixedIndexDb = tempDbPath('index_mixed');
$mPdo = new \PDO('sqlite:' . $mixedSourceDb);
$mPdo->exec('CREATE TABLE docs (id INTEGER PRIMARY KEY, title BLOB)');
$mIns = $mPdo->prepare('INSERT INTO docs (id, title) VALUES (?, ?)');
$mIns->execute([1, mb_convert_encoding('Старый рецепт компота из яблок', 'Windows-1251', 'UTF-8')]);
$mIns->execute([2, 'Новый современный рецепт борща']);
$mIns->execute([3, mb_convert_encoding('Кодировка кои8 для старых систем', 'KOI8-R', 'UTF-8')]);
$mIns->execute([4, mb_convert_encoding('Café München crème brûlée', 'Windows-1252', 'UTF-8')]);

$mixedClient = new Client([
    'storage' => ['type' => 'sqlite', 'path' => $mixedIndexDb],
    'source' => ['dsn' => 'sqlite:' . $mixedSourceDb, 'charset' => 'auto'],
    'indexes' => [
        'docs' => [
            'source' => ['table' => 'docs', 'id_column' => 'id'],
            'fields' => ['title'],
            'return_field' => 'title',
            'fold_diacritics' => true,
        ],
    ],
]);
assertEquals(4, $mixedClient->rebuild('docs'), 'Indexed 4 mixed-encoding rows via charset=auto');
assertEquals('Старый рецепт компота из яблок', $mixedClient->search('docs', 'компота')[0]['field_value'] ?? null, 'Mixed DB: found CP1251 row');
assertEquals('Новый современный рецепт борща', $mixedClient->search('docs', 'борща')[0]['field_value'] ?? null, 'Mixed DB: found UTF-8 row');
assertEquals('Кодировка кои8 для старых систем', $mixedClient->search('docs', 'кодировка')[0]['field_value'] ?? null, 'Mixed DB: found KOI8-R row');
assertEquals('Café München crème brûlée', $mixedClient->search('docs', 'cafe munchen')[0]['field_value'] ?? null, 'Mixed DB: found Windows-1252 row via folded Latin query');

// CJK (Shift_JIS, GBK) and 4-byte emoji UTF-8
$jpSample = '東京ラーメン検索エンジン';
$rawSjis = mb_convert_encoding($jpSample, 'SJIS-win', 'UTF-8');
assertEquals($jpSample, EncodingConverter::toUtf8($rawSjis, 'shift_jis'), 'Convert Shift_JIS -> UTF-8');

$cnSample = '北京烤鸭搜索引擎';
$rawGbk = mb_convert_encoding($cnSample, 'GBK', 'UTF-8');
assertEquals($cnSample, EncodingConverter::toUtf8($rawGbk, 'gbk'), 'Convert GBK -> UTF-8');

// Unicode NFD vs NFC (macOS decomposed characters)
if (class_exists(\Normalizer::class)) {
    $nfd = \Normalizer::normalize('йогурт Україна ёжик café', \Normalizer::FORM_D);
    $nfc = \Normalizer::normalize('йогурт Україна ёжик café', \Normalizer::FORM_C);
    assertTrue($nfd !== $nfc, 'NFD differs from NFC before normalization');
    assertEquals($nfc, EncodingConverter::toUtf8($nfd, 'UTF-8'), 'Normalize NFD -> NFC');

    $tok = new Tokenizer('UTF-8', false);
    assertEquals(['йогурт', 'україна', 'ежик', 'café'], $tok->tokenize($nfd), 'Tokenize NFD text cleanly without splitting combining marks');
}

// Malformed / truncated UTF-8 bytes must NOT break tokenization or JSON storage
$truncatedUtf8 = substr('Вкусный компот из яблок', 0, 15) . "\xFF\xFE\x80 домашний";
$tok = new Tokenizer('UTF-8', false);
$tokensFromBroken = $tok->tokenize($truncatedUtf8);
assertTrue(in_array('вкусный', $tokensFromBroken, true), 'Malformed UTF-8 still preserves valid tokens before bad bytes');
assertTrue(in_array('домашний', $tokensFromBroken, true), 'Malformed UTF-8 still preserves valid tokens after bad bytes');

// 1.3 End-to-end CP1251 Source DB + UTF-8 query + CP1251 query + output_charset
$cp1251SourceDb = tempDbPath('source_cp1251');
$cp1251IndexDb = tempDbPath('index_cp1251');

$srcPdo = new \PDO('sqlite:' . $cp1251SourceDb);
$srcPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$srcPdo->exec('CREATE TABLE dishes (id INTEGER PRIMARY KEY, title BLOB, description BLOB, category BLOB)');
$ins = $srcPdo->prepare('INSERT INTO dishes (id, title, description, category) VALUES (?, ?, ?, ?)');
$ins->execute([1, mb_convert_encoding('Домашний компот', 'Windows-1251', 'UTF-8'), mb_convert_encoding('Свежий напиток из яблок и ягод', 'Windows-1251', 'UTF-8'), mb_convert_encoding('Напитки', 'Windows-1251', 'UTF-8')]);
$ins->execute([2, mb_convert_encoding('Український борщ', 'Windows-1251', 'UTF-8'), mb_convert_encoding('Смачний традиційний борщ з м\'ясом', 'Windows-1251', 'UTF-8'), mb_convert_encoding('Перші страви', 'Windows-1251', 'UTF-8')]);
$ins->execute([3, mb_convert_encoding('Пицца Маргарита 🍕', 'Windows-1251', 'UTF-8'), mb_convert_encoding('Итальянская классика с сыром', 'Windows-1251', 'UTF-8'), mb_convert_encoding('Пицца', 'Windows-1251', 'UTF-8')]);

$cpClient = new Client([
    'storage' => ['type' => 'sqlite', 'path' => $cp1251IndexDb],
    'source' => ['dsn' => 'sqlite:' . $cp1251SourceDb, 'charset' => 'cp1251'],
    'indexes' => [
        'dishes' => [
            'source' => ['table' => 'dishes', 'id_column' => 'id'],
            'fields' => ['title', 'description', 'category'],
            'return_field' => 'title',
            'fuzziness' => 1,
            'transliterate' => false,
        ],
    ],
]);

$indexed = $cpClient->rebuild('dishes');
assertEquals(3, $indexed, 'Indexed 3 CP1251 documents');

// UTF-8 query against CP1251-indexed collection (previously CORRUPTED into mojibake!)
$resUtf8Query = $cpClient->search('dishes', 'компот');
assertEquals(1, count($resUtf8Query), 'UTF-8 query finds CP1251-sourced document');
assertEquals('Домашний компот', $resUtf8Query[0]['field_value'], 'Stored field_value is valid UTF-8 (previously json_encode failed!)');
assertEquals('Напитки', $resUtf8Query[0]['fields']['category'], 'Stored fields JSON preserved properly in UTF-8');

// Raw CP1251 query against the SAME index ALSO works automatically!
$resCp1251Query = $cpClient->search('dishes', mb_convert_encoding('борщ', 'Windows-1251', 'UTF-8'));
assertEquals(1, count($resCp1251Query), 'Raw CP1251 query also finds document automatically');
assertEquals('Український борщ', $resCp1251Query[0]['field_value'], 'Ukrainian CP1251 document found via CP1251 query');

// CP1251 filter value + CP1251 output_charset
$resCp1251Out = $cpClient->search(
    'dishes',
    'компот',
    10,
    ['category' => mb_convert_encoding('Напитки', 'Windows-1251', 'UTF-8')],
    ['output_charset' => 'cp1251']
);
assertEquals(1, count($resCp1251Out), 'CP1251 filter matches stored UTF-8 field');
assertEquals(
    mb_convert_encoding('Домашний компот', 'Windows-1251', 'UTF-8'),
    $resCp1251Out[0]['field_value'],
    'output_charset converts response back to CP1251 cleanly'
);

// syncDocument with UTF-8 data into a CP1251-configured collection
$cpClient->syncDocument('dishes', [
    'id' => 4,
    'title' => 'Свежий морс',
    'description' => 'Клюквенный морс',
    'category' => 'Напитки',
]);
$resSynced = $cpClient->search('dishes', 'клюквенный');
assertEquals(1, count($resSynced), 'UTF-8 syncDocument works on CP1251 collection without mojibake');
assertEquals('Свежий морс', $resSynced[0]['field_value'], 'Synced UTF-8 document returned cleanly');

echo "\n=== 2. Multibyte Fuzzy Matching, Transliteration & Text Analysis Tests ===\n";

// 2.1 Multibyte Damerau-Levenshtein (previously broken due to byte-based levenshtein())
assertEquals(1, FuzzyMatcher::distance('компот', 'компо'), 'MB distance: Cyrillic deletion = 1 (was 2!)');
assertEquals(1, FuzzyMatcher::distance('молоко', 'мулоко'), 'MB distance: Cyrillic cross-lead-byte substitution = 1 (was 2!)');
assertEquals(1, FuzzyMatcher::distance('пица', 'пциа'), 'MB distance: Cyrillic transposition = 1 (was 2!)');
assertEquals(1, FuzzyMatcher::distance('пица', 'піца'), 'MB distance: Russian/Ukrainian и<->і = 1 (was 2!)');
assertEquals(1, FuzzyMatcher::distance('kompot', 'kopmot'), 'MB distance: Latin transposition = 1');
assertEquals(0, FuzzyMatcher::distance('café', 'café'), 'MB distance: identical accented');
assertEquals(1, FuzzyMatcher::distance('café', 'cafe'), 'MB distance: accented substitution = 1 (was 2!)');

// 2.2 Fuzzy search on Cyrillic WITHOUT transliteration (all previously failed with fuzziness=1!)
$resDel = $cpClient->search('dishes', 'компо'); // missing 'т'
assertEquals('1', (string) $resDel[0]['id'], 'Cyrillic deletion typo matches with fuzziness=1 (transliterate=false)');
$resSub = $cpClient->search('dishes', 'кампот'); // 'о' -> 'а'
assertEquals('1', (string) $resSub[0]['id'], 'Cyrillic substitution typo matches with fuzziness=1');
$resTrans = $cpClient->search('dishes', 'копмот'); // transposition 'мп' -> 'пм'
assertEquals('1', (string) $resTrans[0]['id'], 'Cyrillic transposition typo matches with fuzziness=1');
$resApos = $cpClient->search('dishes', 'мясом'); // Ukrainian м'ясом without apostrophe
assertEquals('2', (string) $resApos[0]['id'], 'Ukrainian apostrophe word "м\'ясом" matched by "мясом"');

// 2.3 Phonetic Cyrillic transliteration (previously broken by ICU: борщ->bors, шашлык->saslyk, яблоко->abloko)
assertEquals('borshch', Transliterator::transliterate('борщ'), 'Transliterate борщ -> borshch');
assertEquals('shashlyk', Transliterator::transliterate('шашлык'), 'Transliterate шашлык -> shashlyk');
assertEquals('chashka', Transliterator::transliterate('чашка'), 'Transliterate чашка -> chashka');
assertEquals('yabloko', Transliterator::transliterate('яблоко'), 'Transliterate яблоко -> yabloko');
assertEquals('kompot', Transliterator::transliterate('компот'), 'Transliterate компот -> kompot');
assertEquals('ukraina', Transliterator::transliterate('Україна'), 'Transliterate Україна -> ukraina');
assertEquals('yizha', Transliterator::transliterate('їжа'), 'Transliterate їжа -> yizha');
assertEquals('cafe', Transliterator::transliterate('café'), 'Transliterate café -> cafe');
assertEquals('munchen', Transliterator::transliterate('München'), 'Transliterate München -> munchen');

// 2.4 HTML stripping, ё->е folding, hyphenated compounds, short tokens
$tokHtml = new Tokenizer('UTF-8', false);
$htmlTokens = $tokHtml->tokenize('<p>Вкусный&nbsp;<b>ёжик</b></p><script>var secret=1;</script><div>Wi-Fi &amp; 5G Go</div>');
assertTrue(in_array('вкусный', $htmlTokens, true), 'HTML text extracted');
assertTrue(in_array('ежик', $htmlTokens, true), 'ё folded to е');
assertTrue(in_array('wifi', $htmlTokens, true) && in_array('wi', $htmlTokens, true), 'Hyphenated compound wi-fi emits both parts and joined wifi');
assertTrue(in_array('5g', $htmlTokens, true) && in_array('go', $htmlTokens, true), '2-char meaningful tokens (5g, go) preserved');
assertTrue(!in_array('script', $htmlTokens, true) && !in_array('secret', $htmlTokens, true) && !in_array('nbsp', $htmlTokens, true), 'Script content, HTML tags, and entities stripped');

// 2.5 Optional Stemming (RU, UK, EN) & Stopwords
assertEquals(Stemmer::stem('яблоки', 'ru'), Stemmer::stem('яблоками', 'ru'), 'RU stemmer normalizes яблоки / яблоками');
assertEquals(Stemmer::stem('running', 'en'), Stemmer::stem('runs', 'en'), 'EN stemmer normalizes running / runs');
$tokStop = new Tokenizer('UTF-8', false, ['stopwords' => 'auto']);
assertEquals(['quick', 'fox'], $tokStop->tokenize('The quick and the fox'), 'Stopwords filtered in documents');
assertEquals(['the', 'and'], $tokStop->tokenizeQuery('the and'), 'All-stopword query retains tokens gracefully');

// Stopwords + Transliterate consistency
$tokStopTrans = new Tokenizer('UTF-8', true, ['stopwords' => 'auto']);
assertEquals(['kompot', 'yablok'], $tokStopTrans->tokenize('компот из яблок'), 'Cyrillic stopword stripped before translit');
assertEquals(['kompot', 'yablok'], $tokStopTrans->tokenizeQuery('kompot iz yablok'), 'Transliterated stopword "iz" stripped consistently in query');

echo "\n=== 3. BM25 Ranking, Field Weights, Prefix, Keyboard Layout & Filters Tests ===\n";

$rankDb = tempDbPath('ranking');
$rankClient = new Client([
    'storage' => ['type' => 'sqlite', 'path' => $rankDb],
    'indexes' => [
        'products' => [
            'fields' => ['title', 'content', 'restaurant_id', 'price'],
            'field_weights' => ['title' => 3.0, 'content' => 1.0, 'restaurant_id' => 0.0, 'price' => 0.0],
            'return_field' => 'title',
            'fuzziness' => 'auto',
            'transliterate' => true,
            'prefix_search' => true,
            'keyboard_layout' => true,
        ],
    ],
]);

// 3.1 Single document BM25 score MUST be > 0 (previously 0.0!)
$rankClient->syncDocument('products', [
    'id' => 1,
    'title' => 'Pizza Margherita',
    'content' => 'Classic Italian tomato and mozzarella pizza.',
    'restaurant_id' => 10,
    'price' => 180,
]);
$singleRes = $rankClient->search('products', 'pizza');
assertEquals(1, count($singleRes), 'Single-doc search finds doc');
assertTrue($singleRes[0]['score'] > 0.0, 'Single-doc BM25 score is strictly positive (was 0.0!)');

// Add more docs to test BM25 length normalization, field boost, exact > prefix > fuzzy, multi-term coord
$rankClient->syncDocument('products', [
    'id' => 2,
    'title' => 'Daily Menu Overview',
    'content' => 'Today we have salads, soups, drinks, pasta, risotto, desserts, bread, cheese, olives, and a tiny mention of pizza somewhere in this very long description of our whole restaurant menu.',
    'restaurant_id' => 10,
    'price' => 250,
]);
$rankClient->syncDocument('products', [
    'id' => 3,
    'title' => 'Pizzeria Special',
    'content' => 'Wood fired dough and sauce.',
    'restaurant_id' => 20,
    'price' => 320,
]);
$rankClient->syncDocument('products', [
    'id' => 4,
    'title' => 'Piazza Pasta',
    'content' => 'Homemade spaghetti from the square.',
    'restaurant_id' => 20,
    'price' => 210,
]);
$rankClient->syncDocument('products', [
    'id' => 5,
    'title' => 'Вкусный шашлык и домашний компот',
    'content' => 'Свежий шашлык на мангале с ягодным компотом',
    'restaurant_id' => 99,
    'price' => 450,
]);

// 3.2 Field weights & BM25 length norm: Doc 1 ("Pizza Margherita" in title) MUST beat Doc 2 (long content) and Doc 4 (fuzzy "Piazza")
$pizzaRes = $rankClient->search('products', 'pizza');
assertEquals('1', (string) $pizzaRes[0]['id'], 'Exact + title-weighted short doc ranks #1 for "pizza"');
assertTrue($pizzaRes[0]['score'] > $pizzaRes[1]['score'], 'Doc 1 strictly outranks Doc 2');
// Exact "pizza" (df=2) MUST beat rare fuzzy "piazza" (df=1)!
$idsOrder = array_map(fn($r) => (string) $r['id'], $pizzaRes);
$posDoc1 = array_search('1', $idsOrder, true);
$posDoc2 = array_search('2', $idsOrder, true);
$posDoc4 = array_search('4', $idsOrder, true);
assertTrue($posDoc1 !== false && $posDoc2 !== false && ($posDoc4 === false || $posDoc2 < $posDoc4), 'Exact matches outrank rare fuzzy typo "piazza"');

// 3.3 Cross-alphabet transliteration search ("shashlyk" finds "шашлык", "kompot" finds "компот")
$shashRes = $rankClient->search('products', 'shashlyk');
assertEquals(1, count($shashRes), 'Latin "shashlyk" finds Cyrillic "шашлык"');
assertEquals('5', (string) $shashRes[0]['id'], 'Matched doc #5 for "shashlyk"');

// 3.4 Prefix / Autocomplete search
$prefixRes = $rankClient->search('products', 'margh');
assertEquals(1, count($prefixRes), 'Prefix search "margh" finds "Margherita"');
assertEquals('1', (string) $prefixRes[0]['id'], 'Prefix matched doc #1');

$prefixCyr = $rankClient->search('products', 'комп');
assertEquals(1, count($prefixCyr), 'Cyrillic prefix "комп" finds "компот"');
assertEquals('5', (string) $prefixCyr[0]['id'], 'Cyrillic prefix matched doc #5');

// 3.5 Keyboard layout fallback ("rjvgjn" -> "компот", "зшяяф" -> "pizza")
$kbRu = $rankClient->search('products', 'rjvgjn');
assertTrue(count($kbRu) >= 1 && (string) $kbRu[0]['id'] === '5', 'Keyboard layout fallback: "rjvgjn" -> "компот"');

$kbEn = $rankClient->search('products', 'зшяяф');
assertTrue(count($kbEn) >= 1 && (string) $kbEn[0]['id'] === '1', 'Keyboard layout fallback: "зшяяф" -> "pizza"');

// 3.6 Multi-term match_mode ('and' vs 'or')
$andRes = $rankClient->search('products', 'pizza margherita', 10, [], ['match_mode' => 'and']);
assertEquals(1, count($andRes), 'match_mode=and requires all query terms');
assertEquals('1', (string) $andRes[0]['id'], 'match_mode=and returns only doc #1');

// 3.7 Rich filters (exact, IN-list, range operators, filter-only)
$inFilterRes = $rankClient->search('products', 'pizza', 10, ['restaurant_id' => [10, 20]]);
assertTrue(count($inFilterRes) >= 2, 'IN-array filter matches multiple restaurant_ids');

$rangeRes = $rankClient->search('products', 'pizza', 10, ['price' => ['>=' => 150, '<=' => 200]]);
assertEquals(1, count($rangeRes), 'Range operator filter narrows down by price');
assertEquals('1', (string) $rangeRes[0]['id'], 'Range filter matched doc #1 (price 180)');

$filterOnlyRes = $rankClient->search('products', '', 10, ['restaurant_id' => 99]);
assertEquals(1, count($filterOnlyRes), 'Filter-only search (empty query) returns matching docs');
assertEquals('5', (string) $filterOnlyRes[0]['id'], 'Filter-only search matched doc #5');

// Null filter safety: restaurant_id = null must NOT match filter restaurant_id = 0
$rankClient->syncDocument('products', [
    'id' => 6,
    'title' => 'Null Restaurant Pizza',
    'content' => 'Pizza without restaurant id',
    'restaurant_id' => null,
    'price' => 100,
]);
$nullFilterRes = $rankClient->search('products', 'pizza', 10, ['restaurant_id' => 0]);
assertEquals(0, count($nullFilterRes), 'Null field value does NOT falsely match filter value 0');
$rankClient->deleteDocument('products', 6);

echo "\n=== 4. Storage Lifecycle, Schema Migration, Pagination & Rollback Tests ===\n";

// 4.1 Legacy SQLite schema auto-migration
$legacyDb = tempDbPath('legacy');
$legacyPdo = new \PDO('sqlite:' . $legacyDb);
$legacyPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$legacyPdo->exec("
    CREATE TABLE legacy_documents (id TEXT PRIMARY KEY, fields_json TEXT, length INTEGER);
    CREATE TABLE legacy_terms (id INTEGER PRIMARY KEY AUTOINCREMENT, term TEXT UNIQUE);
    CREATE TABLE legacy_postings (term_id INTEGER, document_id TEXT, frequency INTEGER, PRIMARY KEY (term_id, document_id));
    INSERT INTO legacy_documents VALUES ('1', '{\"title\":\"Компот из яблок\"}', 3);
    INSERT INTO legacy_terms (id, term) VALUES (1, 'компот'), (2, 'яблок');
    INSERT INTO legacy_postings VALUES (1, '1', 1), (2, '1', 1);
");
unset($legacyPdo);

$migClient = new Client([
    'storage' => ['type' => 'sqlite', 'path' => $legacyDb],
    'indexes' => [
        'legacy' => ['fields' => ['title'], 'return_field' => 'title', 'fuzziness' => 1],
    ],
]);
$migRes = $migClient->search('legacy', 'кампот');
assertEquals(1, count($migRes), 'Legacy SQLite DB auto-migrates and supports fuzzy search');
assertEquals('Компот из яблок', $migRes[0]['field_value'], 'Legacy migrated DB returns stored title');

// 4.2 clean() drops _terms table too (previously leaked terms!)
$migClient->clean('legacy');
$checkPdo = new \PDO('sqlite:' . $legacyDb);
$remainingTerms = (int) $checkPdo->query('SELECT COUNT(*) FROM legacy_terms')->fetchColumn();
assertEquals(0, $remainingTerms, 'clean() clears _terms table completely (previously leaked!)');

// 4.3 deleteDocument() & syncDocument() delta consistency
$rankClient->deleteDocument('products', 4);
$afterDel = $rankClient->search('products', 'piazza', 10, [], ['fuzziness' => 0]);
assertEquals(0, count($afterDel), 'deleteDocument removes document and postings');

// 4.4 Invalid collection name rejected (SQL injection guard)
$caughtInvalid = false;
try {
    $storage = new SqliteStorage(':memory:');
    $storage->initialize('bad; DROP TABLE users;--');
} catch (\InvalidArgumentException) {
    $caughtInvalid = true;
}
assertTrue($caughtInvalid, 'Invalid collection name rejected with InvalidArgumentException');

// 4.5 Transaction rollback on source error
$rbStorage = new SqliteStorage(':memory:');
$rbStorage->initialize('items');
$rbIndex = new Index($rbStorage, 'items');
$rbEngine = new Engine($rbIndex, new Tokenizer(), $rbStorage);

$failingSource = new class implements SourceInterface {
    public function getIdColumn(): string
    {
        return 'id';
    }
    public function getDocuments(): \Generator
    {
        yield ['id' => 1, 'title' => 'First item'];
        throw new \RuntimeException('Simulated source failure');
    }
};

$caughtErr = false;
try {
    $rbEngine->indexFromSource($failingSource, ['title']);
} catch (\RuntimeException) {
    $caughtErr = true;
}
assertTrue($caughtErr, 'Source exception propagated');
assertTrue(!$rbStorage->inTransaction(), 'Transaction cleanly rolled back on error');
assertEquals(0, $rbStorage->getTotalDocuments('items'), 'Rolled-back indexing leaves 0 partial docs');

// 4.6 Keyset pagination across multiple chunks (25 rows with chunk_size = 7)
$pagSourceDb = tempDbPath('pag_source');
$pagIndexDb = tempDbPath('pag_index');
$pPdo = new \PDO('sqlite:' . $pagSourceDb);
$pPdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
$pIns = $pPdo->prepare('INSERT INTO items (id, name) VALUES (?, ?)');
for ($i = 1; $i <= 25; $i++) {
    $pIns->execute([$i * 3, "Item number {$i}"]); // non-contiguous IDs
}
$pagClient = new Client([
    'storage' => ['type' => 'sqlite', 'path' => $pagIndexDb],
    'source' => ['dsn' => 'sqlite:' . $pagSourceDb],
    'indexes' => [
        'items' => [
            'source' => ['table' => 'items', 'id_column' => 'id', 'chunk_size' => 7],
            'fields' => ['name'],
            'return_field' => 'name',
        ],
    ],
]);
assertEquals(25, $pagClient->rebuild('items'), 'Keyset pagination indexes all 25 rows across chunks of 7');
assertEquals(25, $pagClient->getStats('items')['total_docs'], 'Total stored docs matches 25');

echo "\n=== 5. Performance Benchmark (5,000 Documents) ===\n";

$benchSourceDb = tempDbPath('bench_source');
$benchIndexDb = tempDbPath('bench_index');

$bPdo = new \PDO('sqlite:' . $benchSourceDb);
$bPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$bPdo->exec('CREATE TABLE articles (id INTEGER PRIMARY KEY, title TEXT, content TEXT, restaurant_id INTEGER)');
$bPdo->beginTransaction();
$bIns = $bPdo->prepare('INSERT INTO articles (title, content, restaurant_id) VALUES (?, ?, ?)');
for ($i = 1; $i <= 5000; $i++) {
    $bIns->execute([
        "Article Title {$i}",
        "This is the content of article {$i}. It contains keywords like fast performance scalable search engine php sqlite.",
        $i % 100,
    ]);
}
$bIns->execute(['Elasticsearch alternative', 'PElastic is a great lightweight alternative for PHP developers.', 1]);
$bIns->execute(['Рецепт напитка', 'Вкусный домашний компот из яблок и ягод.', 10]);
$bPdo->commit();

$benchClient = new Client([
    'storage' => ['type' => 'sqlite', 'path' => $benchIndexDb],
    'source' => ['dsn' => 'sqlite:' . $benchSourceDb, 'charset' => 'utf8mb4'],
    'indexes' => [
        'articles' => [
            'source' => ['table' => 'articles', 'id_column' => 'id', 'chunk_size' => 1000],
            'fields' => ['title', 'content', 'restaurant_id'],
            'field_weights' => ['title' => 3.0, 'content' => 1.0, 'restaurant_id' => 0.0],
            'return_field' => 'title',
            'fuzziness' => 1,
            'transliterate' => true,
        ],
    ],
]);

$t0 = microtime(true);
$benchCount = $benchClient->rebuild('articles');
$indexTime = microtime(true) - $t0;

assertEquals(5002, $benchCount, 'Benchmarked 5,002 documents indexed');

$t1 = microtime(true);
$bRes1 = $benchClient->search('articles', 'lightweight alternative', 5);
$searchExactMs = (microtime(true) - $t1) * 1000;

$t2 = microtime(true);
$bRes2 = $benchClient->search('articles', 'кампот', 5, ['restaurant_id' => 10]);
$searchFuzzyMs = (microtime(true) - $t2) * 1000;

assertTrue(count($bRes1) >= 1 && $bRes1[0]['field_value'] === 'Elasticsearch alternative', 'Benchmark exact search finds target #1');
assertTrue(count($bRes2) === 1 && $bRes2[0]['field_value'] === 'Рецепт напитка', 'Benchmark fuzzy+translit+filter search finds target');

printf("  Indexed %d docs in %.3f s (%.0f docs/sec)\n", $benchCount, $indexTime, $benchCount / max(0.0001, $indexTime));
printf("  Search (exact+prefix+fuzzy, 2 terms): %.2f ms\n", $searchExactMs);
printf("  Search (fuzzy Cyrillic->Latin + filter): %.2f ms\n", $searchFuzzyMs);

echo "\n============================================\n";
echo "Passed: {$passed} | Failed: {$failed}\n";
if ($failed > 0) {
    echo "Failures:\n";
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
echo "ALL TESTS PASSED!\n";
