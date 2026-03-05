<?php

namespace PElastic;

class Transliterator
{
    private static array $cyrillicToLatinMap = [
        'а' => 'a',
        'б' => 'b',
        'в' => 'v',
        'г' => 'g',
        'д' => 'd',
        'е' => 'e',
        'ё' => 'e',
        'ж' => 'zh',
        'з' => 'z',
        'и' => 'i',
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
        'ю' => 'yu',
        'я' => 'ya',
        'є' => 'ye',
        'і' => 'i',
        'ї' => 'yi',
        'ґ' => 'g' // Ukrainian specific
    ];

    public static function transliterate(string $text): string
    {
        // First, check if PHP ext-intl is available for robust transliteration
        if (class_exists('Transliterator') && method_exists('Transliterator', 'create')) {
            $trans = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
            if ($trans !== null) {
                return $trans->transliterate($text);
            }
        }

        // Fallback to manual map for Cyrillic -> Latin
        return strtr($text, self::$cyrillicToLatinMap);
    }
}
