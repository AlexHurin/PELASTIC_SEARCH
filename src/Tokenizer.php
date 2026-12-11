<?php

namespace PElastic;

use PElastic\Analyzer\Stemmer;
use PElastic\Analyzer\Stopwords;
use PElastic\Encoding\EncodingConverter;

/**
 * Full-featured UTF-8 text analyzer & tokenizer with encoding conversion,
 * HTML stripping, Unicode NFC normalization, apostrophe/hyphen handling,
 * optional stemming, stopwords, diacritic folding, and transliteration.
 */
class Tokenizer
{
    private string $sourceEncoding;
    private bool $transliterate;
    private bool $stripHtml;
    private bool $foldYo;
    private bool $foldDiacritics;
    private int $minTokenLength;
    private int $maxTokenLength;
    private string|false $stemming;
    /** @var array<string, true> */
    private array $stopwords;
    /** @var array<string, true> */
    private array $translitStopwords = [];

    /**
     * @param string $sourceEncoding Source charset (e.g. 'UTF-8', 'utf8mb4', 'cp1251', 'koi8-r', 'latin1', 'auto')
     * @param bool $transliterate Enable cross-alphabet transliteration to ASCII Latin
     * @param array $options Optional analyzer settings:
     *   - strip_html (bool, default true)
     *   - fold_yo (bool, default true): fold Russian 'ё' -> 'е'
     *   - fold_diacritics (bool, default false): fold Latin accents (e.g. café -> cafe)
     *   - min_token_length (int, default 2)
     *   - max_token_length (int, default 64)
     *   - stemming (bool|string, default false): false | true | 'auto' | 'en' | 'ru' | 'uk'
     *   - stopwords (bool|string|array, default false): false | true | 'auto' | 'en'|'ru'|'uk' | string[]
     */
    public function __construct(
        string $sourceEncoding = 'UTF-8',
        bool $transliterate = false,
        array $options = []
    ) {
        $this->sourceEncoding = EncodingConverter::normalizeEncoding($sourceEncoding);
        $this->transliterate = $transliterate;
        $this->stripHtml = (bool) ($options['strip_html'] ?? true);
        $this->foldYo = (bool) ($options['fold_yo'] ?? true);
        $this->foldDiacritics = (bool) ($options['fold_diacritics'] ?? false);
        $this->minTokenLength = max(1, (int) ($options['min_token_length'] ?? 2));
        $this->maxTokenLength = max(8, (int) ($options['max_token_length'] ?? 64));

        $stemOption = $options['stemming'] ?? false;
        if ($stemOption === true) {
            $this->stemming = 'auto';
        } elseif (is_string($stemOption) && trim($stemOption) !== '') {
            $this->stemming = strtolower(trim($stemOption));
        } else {
            $this->stemming = false;
        }

        $this->stopwords = Stopwords::resolve($options['stopwords'] ?? false);
        if ($this->transliterate && !empty($this->stopwords)) {
            foreach (array_keys($this->stopwords) as $sw) {
                $tSw = Transliterator::transliterate($sw);
                if ($tSw !== '') {
                    $this->translitStopwords[$tSw] = true;
                }
            }
        }
    }

    public function getSourceEncoding(): string
    {
        return $this->sourceEncoding;
    }

    public function isTransliterateEnabled(): bool
    {
        return $this->transliterate;
    }

    /**
     * Tokenize document text using the configured source encoding.
     *
     * @param string $text Input text
     * @param string|null $encodingOverride Optional per-call encoding override
     * @param bool $smartUtf8 If true, preserve text that is already valid UTF-8
     * @return string[]
     */
    public function tokenize(string $text, ?string $encodingOverride = null, bool $smartUtf8 = false): array
    {
        return $this->analyze($text, $encodingOverride ?? $this->sourceEncoding, $smartUtf8, false);
    }

    /**
     * Tokenize a search query safely.
     * By default uses smart UTF-8 handling so UTF-8 queries work seamlessly even when
     * the indexed source database is in cp1251/koi8-r/latin1, AND legacy-encoded queries
     * in sourceEncoding also work automatically.
     *
     * @param string $query Raw search query
     * @param string|null $queryEncoding Explicit query encoding (null or 'auto' = smart UTF-8 + source fallback)
     * @return string[]
     */
    public function tokenizeQuery(string $query, ?string $queryEncoding = null): array
    {
        if ($queryEncoding === null || strtolower(trim($queryEncoding)) === 'auto') {
            $fallback = $this->sourceEncoding;
            $tokens = $this->analyze($query, $fallback, true, true);
        } else {
            $tokens = $this->analyze($query, $queryEncoding, false, true);
        }

        return $tokens;
    }

    /**
     * Core text analysis pipeline.
     *
     * @return string[]
     */
    private function analyze(string $text, string $encoding, bool $smartUtf8, bool $isQuery): array
    {
        if ($text === '') {
            return [];
        }

        // 1. Convert to clean, valid, NFC-normalized UTF-8
        $text = EncodingConverter::toUtf8($text, $encoding, $smartUtf8, true);
        if ($text === '') {
            return [];
        }

        // 2. Strip HTML tags and decode HTML entities (preserving spaces between tags)
        if ($this->stripHtml) {
            $text = $this->cleanHtml($text);
        }

        // 3. Remove invisible characters (soft hyphen, zero-width spaces/joiners, BOM)
        $text = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? $text;

        // 4. Lowercase in UTF-8
        $text = mb_strtolower($text, 'UTF-8');

        // 5. Fold Russian ё -> е
        if ($this->foldYo && str_contains($text, 'ё')) {
            $text = str_replace('ё', 'е', $text);
        }

        // 6. Join internal apostrophes inside words (Ukrainian "м'ясо" -> "мясо", "O'Reilly" -> "oreilly")
        if (strpbrk($text, "'’ʼ`") !== false) {
            $text = preg_replace("/(?<=\\p{L})['’ʼ`](?=\\p{L})/u", '', $text) ?? $text;
        }

        // 7. Optional Latin diacritic folding (when full transliteration is off)
        if ($this->foldDiacritics && !$this->transliterate) {
            $text = Transliterator::foldLatinDiacritics($text);
        }

        // 8. Extract word & hyphenated compound tokens (Unicode letters & digits)
        if (!preg_match_all('/[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*/u', $text, $matches)) {
            return [];
        }

        $rawWords = [];
        foreach ($matches[0] as $match) {
            if (!str_contains($match, '-')) {
                $rawWords[] = $match;
                continue;
            }

            // Split hyphenated compounds (e.g. "wi-fi", "server-side", "санкт-петербург")
            $parts = explode('-', $match);
            $hasShortPart = false;
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }
                if (mb_strlen($part, 'UTF-8') <= 3) {
                    $hasShortPart = true;
                }
                $rawWords[] = $part;
            }

            // For short/brand compounds (like "wi-fi", "e-mail", "co-op"), also emit joined form ("wifi", "email")
            if ($hasShortPart) {
                $joined = implode('', $parts);
                $joinedLen = mb_strlen($joined, 'UTF-8');
                if ($joinedLen >= $this->minTokenLength && $joinedLen <= $this->maxTokenLength) {
                    $rawWords[] = $joined;
                }
            }
        }

        // 9. Filter by length, stopwords, stem, and transliterate
        $tokens = [];
        $fallbackTokens = []; // Used for queries if every word was filtered as a stopword

        foreach ($rawWords as $word) {
            $len = mb_strlen($word, 'UTF-8');
            if ($len < $this->minTokenLength) {
                continue;
            }
            if ($len > $this->maxTokenLength) {
                $word = mb_substr($word, 0, $this->maxTokenLength, 'UTF-8');
            }

            $isStopword = !empty($this->stopwords) && isset($this->stopwords[$word]);

            $processed = $word;
            if ($this->stemming !== false) {
                $processed = Stemmer::stem($processed, $this->stemming);
            }

            if ($this->transliterate) {
                $processed = Transliterator::transliterate($processed);
                // Re-clean non-alphanumeric chars that transliteration might leave
                $processed = preg_replace('/[^a-z0-9]/', '', $processed) ?? $processed;
                if (!$isStopword && !empty($this->translitStopwords) && isset($this->translitStopwords[$processed])) {
                    $isStopword = true;
                }
            }

            $procLen = mb_strlen($processed, 'UTF-8');
            if ($procLen < $this->minTokenLength) {
                continue;
            }
            if ($procLen > $this->maxTokenLength) {
                $processed = mb_substr($processed, 0, $this->maxTokenLength, 'UTF-8');
            }

            if ($isStopword) {
                if ($isQuery) {
                    $fallbackTokens[] = $processed;
                }
                continue;
            }

            $tokens[] = $processed;
        }

        // If a query consisted solely of stopwords (e.g. "to be or not to be"), retain them so search works
        if ($isQuery && empty($tokens) && !empty($fallbackTokens)) {
            return $fallbackTokens;
        }

        return $tokens;
    }

    /**
     * Safely strip HTML/XML tags (inserting spaces between tags) and decode HTML entities.
     */
    private function cleanHtml(string $text): string
    {
        if (str_contains($text, '<')) {
            // Drop script/style content and HTML comments completely
            $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/isu', ' ', $text) ?? $text;
            $text = preg_replace('/<!--.*?-->/su', ' ', $text) ?? $text;
            // Replace HTML tags with spaces (preserves non-tag comparisons like "2 < 5")
            $text = preg_replace('/<\/?[a-zA-Z][a-zA-Z0-9:-]*(?:\s[^>]*)?\/?>/u', ' ', $text) ?? $text;
        }

        if (str_contains($text, '&')) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Convert non-breaking spaces (U+00A0) to normal spaces
            $text = str_replace("\u{00A0}", ' ', $text);
        }

        return $text;
    }
}
