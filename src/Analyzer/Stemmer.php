<?php

namespace PElastic\Analyzer;

/**
 * Lightweight, zero-dependency UTF-8 stemmer supporting Russian, Ukrainian, and English.
 * Designed to increase search recall for inflected word forms while avoiding over-stemming.
 */
class Stemmer
{
    private const RU_VOWELS = 'аеиоуыэюя';
    private const UK_VOWELS = 'аеиоуєіїюя';

    /**
     * Stem a single lowercase UTF-8 token.
     *
     * @param string $word Lowercase UTF-8 word
     * @param string $language 'auto', 'ru', 'uk', or 'en'
     */
    public static function stem(string $word, string $language = 'auto'): string
    {
        $len = mb_strlen($word, 'UTF-8');
        if ($len < 4) {
            return $word;
        }

        // Skip purely numeric or mixed digit tokens (e.g. "2026", "4k", "v2")
        if (preg_match('/\d/', $word) === 1) {
            return $word;
        }

        $lang = strtolower(trim($language));

        if ($lang === 'auto') {
            if (preg_match('/[єіїґ]/u', $word) === 1) {
                $lang = 'uk';
            } elseif (preg_match('/[\x{0400}-\x{04FF}]/u', $word) === 1) {
                $lang = 'ru';
            } elseif (preg_match('/\A[a-z]+\z/', $word) === 1) {
                $lang = 'en';
            } else {
                return $word;
            }
        }

        return match ($lang) {
            'ru' => self::stemRussian($word),
            'uk' => self::stemUkrainian($word),
            'en' => self::stemEnglish($word),
            default => $word,
        };
    }

    /**
     * Snowball / Porter algorithm for Russian (operates on UTF-8 Cyrillic after ё -> е folding).
     */
    private static function stemRussian(string $word): string
    {
        // Split at RV (region after first vowel)
        if (!preg_match('/^(.*?[' . self::RU_VOWELS . '])(.*)$/u', $word, $m)) {
            return $word;
        }

        $start = $m[1];
        $rv = $m[2];
        if ($rv === '') {
            return $word;
        }

        // Step 1: Perfective gerund or Reflexive + Adjective/Verb/Noun
        $origRv = $rv;
        $rv = preg_replace('/((ив|ивши|ившись|ыв|ывши|ывшись)|((?<=[ая])(в|вши|вшись)))$/u', '', $rv);
        if ($rv === $origRv) {
            // Reflexive
            $rv = preg_replace('/(ся|сь)$/u', '', $rv);

            // Adjective
            $before = $rv;
            $rv = preg_replace('/(ее|ие|ые|ое|ими|ыми|ей|ий|ый|ой|ем|им|ым|ом|его|ого|ему|ому|их|ых|ую|юю|ая|яя|ою|ею)$/u', '', $rv);
            if ($rv !== $before) {
                // Participle after adjective
                $rv = preg_replace('/((ивш|ывш|ующ)|((?<=[ая])(ем|нн|вш|ющ|щ)))$/u', '', $rv);
            } else {
                // Verb
                $before = $rv;
                $rv = preg_replace('/((ила|ыла|ена|ейте|уйте|ите|или|ыли|ей|уй|ил|ыл|им|ым|ен|ило|ыло|ено|ят|ует|уют|ит|ыт|ены|ить|ыть|ишь|ую|ю)|((?<=[ая])(ла|на|ете|йте|ли|й|л|ем|н|ло|но|ет|ют|ны|ть|ешь|нно)))$/u', '', $rv);
                if ($rv === $before) {
                    // Noun
                    $rv = preg_replace('/(а|ев|ов|ие|ье|е|иями|ями|ами|еи|ии|и|ией|ей|ой|ий|й|иям|ям|ием|ем|ам|ом|о|у|ах|иях|ях|ы|ь|ию|ью|ю|ия|ья|я)$/u', '', $rv);
                }
            }
        }

        // Step 2: Remove trailing 'и'
        $rv = preg_replace('/и$/u', '', $rv);

        // Step 3: Derivational in R2
        if (preg_match('/[^' . self::RU_VOWELS . '][' . self::RU_VOWELS . '].*(ост|ость)$/u', $rv)) {
            $rv = preg_replace('/(ост|ость)$/u', '', $rv);
        }

        // Step 4: Superlative / double н / soft sign
        $before = $rv;
        $rv = preg_replace('/ь$/u', '', $rv);
        if ($rv === $before) {
            $rv = preg_replace('/(ейш|ейше)$/u', '', $rv);
            $rv = preg_replace('/нн$/u', 'н', $rv);
        }

        $result = $start . $rv;
        return mb_strlen($result, 'UTF-8') >= 2 ? $result : $word;
    }

    /**
     * Lightweight Porter-inspired stemmer for Ukrainian.
     */
    private static function stemUkrainian(string $word): string
    {
        if (!preg_match('/^(.*?[' . self::UK_VOWELS . '])(.*)$/u', $word, $m)) {
            return $word;
        }

        $start = $m[1];
        $rv = $m[2];
        if ($rv === '') {
            return $word;
        }

        // Reflexive
        $rv = preg_replace('/(ся|сь)$/u', '', $rv);

        // Adjective endings
        $before = $rv;
        $rv = preg_replace('/(ими|ій|ий|ая|яя|ою|ею|є|ій|ого|ему|ому|их|іх|ої|ої|у|ю|им|ім|ою|ими|іми|их|іх|ові|еві|єві)$/u', '', $rv);
        if ($rv === $before) {
            // Verb endings
            $before = $rv;
            $rv = preg_replace('/(увати|ювати|ити|іти|ати|яти|уть|ють|ать|ять|емо|ємо|имо|їмо|ете|єте|ите|їте|ала|яла|ила|іла|али|яли|или|іли|ав|яв|ив|ів|учи|ючи|ачи|ячи|ти|ть)$/u', '', $rv);
            if ($rv === $before) {
                // Noun endings
                $rv = preg_replace('/(ові|еві|єві|ами|ями|ями|ах|ях|ів|їв|ей|ою|ею|єю|ом|ем|єм|ам|ям|ія|ій|ї|і|и|а|я|о|е|у|ю|ь)$/u', '', $rv);
            }
        }

        $rv = preg_replace('/ь$/u', '', $rv);
        $rv = preg_replace('/нн$/u', 'н', $rv);

        $result = $start . $rv;
        return mb_strlen($result, 'UTF-8') >= 2 ? $result : $word;
    }

    /**
     * Lightweight English suffix stemmer (safe for search indexing).
     */
    private static function stemEnglish(string $word): string
    {
        $orig = $word;

        // Plurals & 3rd person singular
        if (str_ends_with($word, 'ies') && strlen($word) > 4) {
            $word = substr($word, 0, -3) . 'y';
        } elseif (str_ends_with($word, 'sses') || str_ends_with($word, 'ches') || str_ends_with($word, 'shes') || str_ends_with($word, 'xes') || str_ends_with($word, 'zes')) {
            $word = substr($word, 0, -2);
        } elseif (str_ends_with($word, 's') && !str_ends_with($word, 'ss') && !str_ends_with($word, 'us') && !str_ends_with($word, 'is') && strlen($word) > 3) {
            $word = substr($word, 0, -1);
        }

        // -ing / -ed
        if (str_ends_with($word, 'ing') && strlen($word) > 5 && preg_match('/[aeiouy]/', substr($word, 0, -3))) {
            $stem = substr($word, 0, -3);
            if (preg_match('/([bcdfghjklmnpqrstvwxz])\1$/', $stem) && !preg_match('/(ss|ll|zz)$/', $stem)) {
                $stem = substr($stem, 0, -1);
            }
            $word = $stem;
        } elseif (str_ends_with($word, 'ed') && strlen($word) > 4 && preg_match('/[aeiouy]/', substr($word, 0, -2))) {
            $stem = substr($word, 0, -2);
            if (preg_match('/([bcdfghjklmnpqrstvwxz])\1$/', $stem) && !preg_match('/(ss|ll|zz)$/', $stem)) {
                $stem = substr($stem, 0, -1);
            }
            $word = $stem;
        }

        // Common derivational suffixes on longer words
        $suffixes = [
            'ational' => 'ate',
            'tional' => 'tion',
            'ization' => 'ize',
            'fulness' => 'ful',
            'iveness' => 'ive',
            'ousness' => 'ous',
            'ability' => 'able',
            'ibility' => 'ible',
            'ments' => '',
            'ment' => '',
            'ness' => '',
            'able' => '',
            'ible' => '',
            'ally' => '',
            'ly' => '',
        ];

        foreach ($suffixes as $suffix => $replacement) {
            if (str_ends_with($word, $suffix) && (strlen($word) - strlen($suffix) + strlen($replacement)) >= 4) {
                $word = substr($word, 0, -strlen($suffix)) . $replacement;
                break;
            }
        }

        return strlen($word) >= 3 ? $word : $orig;
    }
}
