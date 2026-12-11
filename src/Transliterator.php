<?php

namespace PElastic;

/**
 * Deterministic cross-alphabet transliterator, Latin diacritic folder,
 * and keyboard layout switcher (QWERTY <-> Cyrillic RU/UK).
 */
class Transliterator
{
    /** @var array<string, string> Phonetic Russian/Ukrainian/Belarusian Cyrillic -> Latin map */
    private const CYRILLIC_TO_LATIN = [
        'а' => 'a',
        'б' => 'b',
        'в' => 'v',
        'г' => 'g',
        'ґ' => 'g',
        'д' => 'd',
        'е' => 'e',
        'ё' => 'e',
        'ж' => 'zh',
        'з' => 'z',
        'и' => 'i',
        'і' => 'i',
        'ї' => 'i',
        'й' => 'y',
        'к' => 'k',
        'л' => 'l',
        'м' => 'm',
        'н' => 'n',
        'о' => 'o',
        'п' => 'p',
        'р' => 'r',
        'с' => 's',
        'т' => 't',
        'у' => 'u',
        'ў' => 'u',
        'ф' => 'f',
        'х' => 'kh',
        'ц' => 'ts',
        'ч' => 'ch',
        'ш' => 'sh',
        'щ' => 'shch',
        'ъ' => '',
        'ы' => 'y',
        'ь' => '',
        'э' => 'e',
        'є' => 'e',
        'ю' => 'yu',
        'я' => 'ya',
    ];

    /** @var array<string, string> Fallback map for common European Latin diacritics without ext-intl */
    private const LATIN_DIACRITICS = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'æ' => 'ae',
        'ç' => 'c', 'ć' => 'c', 'ĉ' => 'c', 'ċ' => 'c', 'č' => 'c',
        'ď' => 'd', 'đ' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ĝ' => 'g', 'ğ' => 'g', 'ġ' => 'g', 'ģ' => 'g',
        'ĥ' => 'h', 'ħ' => 'h',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ĩ' => 'i', 'ī' => 'i', 'ĭ' => 'i', 'į' => 'i', 'ı' => 'i',
        'ĵ' => 'j',
        'ķ' => 'k',
        'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l', 'ŀ' => 'l', 'ł' => 'l',
        'ñ' => 'n', 'ń' => 'n', 'ņ' => 'n', 'ň' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ŏ' => 'o', 'ő' => 'o',
        'œ' => 'oe',
        'ŕ' => 'r', 'ŗ' => 'r', 'ř' => 'r',
        'ś' => 's', 'ŝ' => 's', 'ş' => 's', 'š' => 's', 'ß' => 'ss',
        'ţ' => 't', 'ť' => 't', 'ŧ' => 't',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ũ' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ŵ' => 'w',
        'ý' => 'y', 'ÿ' => 'y', 'ŷ' => 'y',
        'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
    ];

    /** @var array<string, string> QWERTY -> Russian ЙЦУКЕН layout map */
    private const EN_TO_RU_LAYOUT = [
        'q' => 'й', 'w' => 'ц', 'e' => 'у', 'r' => 'к', 't' => 'е', 'y' => 'н', 'u' => 'г', 'i' => 'ш', 'o' => 'щ', 'p' => 'з',
        '[' => 'х', ']' => 'ъ',
        'a' => 'ф', 's' => 'ы', 'd' => 'в', 'f' => 'а', 'g' => 'п', 'h' => 'р', 'j' => 'о', 'k' => 'л', 'l' => 'д',
        ';' => 'ж', '\'' => 'э',
        'z' => 'я', 'x' => 'ч', 'c' => 'с', 'v' => 'м', 'b' => 'и', 'n' => 'т', 'm' => 'ь',
        ',' => 'б', '.' => 'ю', '`' => 'ё',
    ];

    /** @var array<string, string> QWERTY -> Ukrainian ЙЦУКЕН layout differences over RU */
    private const EN_TO_UK_LAYOUT = [
        's' => 'і',
        ']' => 'ї',
        '\'' => 'є',
        '`' => '\'',
    ];

    /** @var array<string, string>|null Reverse Cyrillic -> QWERTY layout map */
    private static ?array $cyrToEnLayout = null;

    /** @var \Transliterator|false|null Cached ICU Transliterator instance */
    private static \Transliterator|false|null $intlTransliterator = null;

    /** @var \Transliterator|false|null Cached ICU Latin diacritic folder */
    private static \Transliterator|false|null $intlLatinAscii = null;

    /**
     * Transliterate text into clean lowercase ASCII Latin.
     * Uses a consistent, human-phonetic map for Cyrillic (Russian/Ukrainian/Belarusian)
     * and falls through to cached ICU / diacritic folding for all other scripts.
     */
    public static function transliterate(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Fast path for pure ASCII
        if (preg_match('/[\x80-\xFF]/', $text) === 0) {
            return strtolower($text);
        }

        $text = mb_strtolower($text, 'UTF-8');

        // 1. Word-initial Ukrainian 'ї' -> 'yi', 'є' -> 'ye' (e.g., їжа -> yizha, європа -> yevropa; Київ -> kiiv, Україна -> ukraina)
        if (str_contains($text, 'ї') || str_contains($text, 'є')) {
            $text = preg_replace('/(?<![\p{L}\p{N}])ї/u', 'yi', $text) ?? $text;
            $text = preg_replace('/(?<![\p{L}\p{N}])є/u', 'ye', $text) ?? $text;
        }

        // 2. Consistent phonetic Cyrillic -> Latin conversion (works identically with or without ext-intl)
        if (preg_match('/[\x{0400}-\x{04FF}]/u', $text) === 1) {
            $text = strtr($text, self::CYRILLIC_TO_LATIN);
        }

        // 3. If pure ASCII now, done!
        if (preg_match('/[\x80-\xFF]/', $text) === 0) {
            return $text;
        }

        // 4. Handle accented Latin and any other scripts (Greek, Arabic, Georgian, etc.) via cached ICU
        $intl = self::getIntlTransliterator();
        if ($intl !== null) {
            $result = $intl->transliterate($text);
            if ($result !== false) {
                return $result;
            }
        }

        // 5. Fallback for accented Latin without ext-intl
        return strtr($text, self::LATIN_DIACRITICS);
    }

    /**
     * Fold Latin diacritics only (e.g. "café" -> "cafe", "München" -> "munchen"),
     * leaving Cyrillic and other non-Latin scripts untouched.
     */
    public static function foldLatinDiacritics(string $text): string
    {
        if ($text === '' || preg_match('/[\x80-\xFF]/', $text) === 0) {
            return $text;
        }

        $intl = self::getIntlLatinAscii();
        if ($intl !== null) {
            $result = $intl->transliterate($text);
            if ($result !== false) {
                return $result;
            }
        }

        return strtr($text, self::LATIN_DIACRITICS);
    }

    /**
     * Generate alternative keyboard-layout interpretations of a query string
     * (e.g. user typed "rjvgjn" on EN layout intending "компот", or "зшяяф" intending "pizza").
     *
     * @return string[] Alternative layout strings (empty if none apply)
     */
    public static function switchKeyboardLayout(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $lower = mb_strtolower($text, 'UTF-8');

        $hasLatin = preg_match('/[a-z]/', $lower) === 1;
        $hasCyrillic = preg_match('/[\x{0400}-\x{04FF}]/u', $lower) === 1;

        $alternatives = [];

        if ($hasLatin && !$hasCyrillic) {
            // Convert QWERTY -> Russian ЙЦУКЕН
            $ru = strtr($lower, self::EN_TO_RU_LAYOUT);
            if ($ru !== $lower) {
                $alternatives[] = $ru;
            }

            // Also try QWERTY -> Ukrainian ЙЦУКЕН if layout-divergent keys appear
            if (strpbrk($lower, "s]'") !== false) {
                $ukMap = array_merge(self::EN_TO_RU_LAYOUT, self::EN_TO_UK_LAYOUT);
                $uk = strtr($lower, $ukMap);
                if ($uk !== $lower && $uk !== $ru) {
                    $alternatives[] = $uk;
                }
            }
        } elseif ($hasCyrillic && !$hasLatin) {
            // Convert Russian/Ukrainian ЙЦУКЕН -> QWERTY
            $en = strtr($lower, self::getCyrToEnLayout());
            if ($en !== $lower) {
                $alternatives[] = $en;
            }
        }

        return $alternatives;
    }

    private static function getCyrToEnLayout(): array
    {
        if (self::$cyrToEnLayout === null) {
            self::$cyrToEnLayout = array_flip(self::EN_TO_RU_LAYOUT);
            self::$cyrToEnLayout['і'] = 's';
            self::$cyrToEnLayout['ї'] = ']';
            self::$cyrToEnLayout['є'] = '\'';
            self::$cyrToEnLayout['ґ'] = 'u';
        }
        return self::$cyrToEnLayout;
    }

    private static function getIntlTransliterator(): ?\Transliterator
    {
        if (self::$intlTransliterator === null) {
            if (class_exists(\Transliterator::class) && method_exists(\Transliterator::class, 'create')) {
                $t = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
                self::$intlTransliterator = $t ?? false;
            } else {
                self::$intlTransliterator = false;
            }
        }

        return self::$intlTransliterator instanceof \Transliterator ? self::$intlTransliterator : null;
    }

    private static function getIntlLatinAscii(): ?\Transliterator
    {
        if (self::$intlLatinAscii === null) {
            if (class_exists(\Transliterator::class) && method_exists(\Transliterator::class, 'create')) {
                $t = \Transliterator::create('Latin-ASCII');
                self::$intlLatinAscii = $t ?? false;
            } else {
                self::$intlLatinAscii = false;
            }
        }

        return self::$intlLatinAscii instanceof \Transliterator ? self::$intlLatinAscii : null;
    }
}
