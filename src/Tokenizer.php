<?php

namespace PElastic;

class Tokenizer
{
    public function __construct(private string $sourceEncoding = 'UTF-8', private bool $transliterate = false)
    {
    }

    /**
     * Tokenize text into an array of terms.
     * Extracts alphanumeric words greater than 2 characters and lowercases them.
     */
    public function tokenize(string $text): array
    {
        // Convert to UTF-8 if the source is in another encoding
        if (strtoupper($this->sourceEncoding) !== 'UTF-8') {
            $text = mb_convert_encoding($text, 'UTF-8', $this->sourceEncoding);
        }

        $text = mb_strtolower($text, 'UTF-8');

        if ($this->transliterate) {
            $text = Transliterator::transliterate($text);
        }
        // Basic punctuation removal and word splitting
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);

        $tokens = [];
        foreach ($matches[0] ?? [] as $match) {
            if (mb_strlen($match, 'UTF-8') > 2) { // Filter out very short words
                $tokens[] = $match;
            }
        }

        return $tokens;
    }
}
