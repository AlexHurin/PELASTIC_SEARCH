<?php

namespace PElastic\Encoding;

/**
 * Handles charset normalization, smart encoding detection, BOM stripping,
 * UTF-8 sanitization, Unicode NFC normalization, and output encoding conversion.
 */
class EncodingConverter
{
    /** @var array<string, string> Normalized alias => canonical encoding name */
    private const ALIASES = [
        // UTF-8 & MySQL UTF-8 variants
        'utf8' => 'UTF-8',
        'utf8mb3' => 'UTF-8',
        'utf8mb4' => 'UTF-8',
        'unicode' => 'UTF-8',

        // ASCII
        'ascii' => 'ASCII',
        'usascii' => 'ASCII',
        'ansix341968' => 'ASCII',

        // Windows / ANSI code pages
        'cp1250' => 'Windows-1250',
        'win1250' => 'Windows-1250',
        'windows1250' => 'Windows-1250',
        'cp1251' => 'Windows-1251',
        'win1251' => 'Windows-1251',
        'windows1251' => 'Windows-1251',
        'xcp1251' => 'Windows-1251',
        'cp1252' => 'Windows-1252',
        'win1252' => 'Windows-1252',
        'windows1252' => 'Windows-1252',
        'latin1' => 'Windows-1252', // MySQL latin1 is superset Windows-1252
        'cp1253' => 'Windows-1253',
        'win1253' => 'Windows-1253',
        'windows1253' => 'Windows-1253',
        'cp1254' => 'Windows-1254',
        'win1254' => 'Windows-1254',
        'windows1254' => 'Windows-1254',
        'latin5' => 'Windows-1254',
        'cp1255' => 'Windows-1255',
        'win1255' => 'Windows-1255',
        'windows1255' => 'Windows-1255',
        'cp1256' => 'Windows-1256',
        'win1256' => 'Windows-1256',
        'windows1256' => 'Windows-1256',
        'cp1257' => 'Windows-1257',
        'win1257' => 'Windows-1257',
        'windows1257' => 'Windows-1257',
        'cp1258' => 'Windows-1258',
        'win1258' => 'Windows-1258',
        'windows1258' => 'Windows-1258',

        // ISO-8859 family
        'iso88591' => 'ISO-8859-1',
        'iso88592' => 'ISO-8859-2',
        'latin2' => 'ISO-8859-2',
        'iso88593' => 'ISO-8859-3',
        'iso88594' => 'ISO-8859-4',
        'iso88595' => 'ISO-8859-5',
        'cyrillic' => 'ISO-8859-5',
        'iso88596' => 'ISO-8859-6',
        'iso88597' => 'ISO-8859-7',
        'iso88598' => 'ISO-8859-8',
        'iso88599' => 'ISO-8859-9',
        'iso885910' => 'ISO-8859-10',
        'iso885913' => 'ISO-8859-13',
        'iso885914' => 'ISO-8859-14',
        'iso885915' => 'ISO-8859-15',
        'latin9' => 'ISO-8859-15',
        'iso885916' => 'ISO-8859-16',

        // Legacy Cyrillic (KOI8, DOS CP866, MacCyrillic)
        'koi8r' => 'KOI8-R',
        'koi8u' => 'KOI8-U',
        'cp866' => 'CP866',
        'ibm866' => 'CP866',
        'dos866' => 'CP866',
        '866' => 'CP866',
        'csibm866' => 'CP866',
        'cp850' => 'CP850',
        'ibm850' => 'CP850',
        'cp852' => 'CP852',
        'ibm852' => 'CP852',
        'maccyrillic' => 'MACCYRILLIC',
        'xmaccyrillic' => 'MACCYRILLIC',
        'macroman' => 'MACINTOSH',
        'macintosh' => 'MACINTOSH',
        'xmacroman' => 'MACINTOSH',

        // UTF-16 / UTF-32 / UCS
        'utf16' => 'UTF-16',
        'utf16le' => 'UTF-16LE',
        'utf16be' => 'UTF-16BE',
        'utf32' => 'UTF-32',
        'utf32le' => 'UTF-32LE',
        'utf32be' => 'UTF-32BE',
        'ucs2' => 'UCS-2',
        'ucs2le' => 'UCS-2LE',
        'ucs2be' => 'UCS-2BE',

        // Asian encodings
        'gbk' => 'GBK',
        'cp936' => 'GBK',
        'gb2312' => 'EUC-CN',
        'euccn' => 'EUC-CN',
        'gb18030' => 'GB18030',
        'big5' => 'BIG-5',
        'cp950' => 'BIG-5',
        'shiftjis' => 'SJIS-win',
        'sjis' => 'SJIS-win',
        'sjiswin' => 'SJIS-win',
        'cp932' => 'SJIS-win',
        'ms932' => 'SJIS-win',
        'eucjp' => 'EUC-JP',
        'euckr' => 'EUC-KR',
        'cp949' => 'EUC-KR',
        'tis620' => 'Windows-874',
        'cp874' => 'Windows-874',
        'windows874' => 'Windows-874',

        // Auto detection
        'auto' => 'auto',
    ];

    /** @var array<string, string>|null Map of lowercase mbstring encoding/alias => canonical mbstring name */
    private static ?array $mbEncodingsMap = null;

    /** @var array<string, bool> Cache of encodings where pure ASCII bytes are unchanged */
    private const ASCII_SUPERSETS = [
        'UTF-8' => true,
        'ASCII' => true,
        'Windows-1250' => true,
        'Windows-1251' => true,
        'Windows-1252' => true,
        'Windows-1253' => true,
        'Windows-1254' => true,
        'Windows-1255' => true,
        'Windows-1256' => true,
        'Windows-1257' => true,
        'Windows-1258' => true,
        'ISO-8859-1' => true,
        'ISO-8859-2' => true,
        'ISO-8859-5' => true,
        'ISO-8859-15' => true,
        'KOI8-R' => true,
        'KOI8-U' => true,
        'CP866' => true,
        'CP850' => true,
        'CP852' => true,
        'MACCYRILLIC' => true,
        'MACINTOSH' => true,
        'GBK' => true,
        'EUC-CN' => true,
        'GB18030' => true,
        'BIG-5' => true,
        'EUC-JP' => true,
        'EUC-KR' => true,
        'Windows-874' => true,
    ];

    /** @var string[] Default order of single-byte encodings for auto-detection fallback */
    private const DEFAULT_DETECT_CANDIDATES = [
        'Windows-1251',
        'KOI8-U',
        'KOI8-R',
        'CP866',
        'Windows-1252',
        'ISO-8859-5',
    ];

    /**
     * Normalize any user/MySQL/IANA charset alias to a canonical encoding name.
     */
    public static function normalizeEncoding(?string $encoding): string
    {
        if ($encoding === null || trim($encoding) === '') {
            return 'UTF-8';
        }

        $trimmed = trim($encoding);
        $lower = strtolower($trimmed);

        // Handle MySQL collations passed as charset (e.g., utf8mb4_unicode_ci, cp1251_general_ci)
        if (str_contains($lower, '_')) {
            $prefix = explode('_', $lower, 2)[0];
            $prefixCompact = preg_replace('/[^a-z0-9]/', '', $prefix);
            if ($prefixCompact !== '' && isset(self::ALIASES[$prefixCompact])) {
                return self::ALIASES[$prefixCompact];
            }
        }

        $compact = preg_replace('/[^a-z0-9]/', '', $lower);
        if (isset(self::ALIASES[$compact])) {
            return self::ALIASES[$compact];
        }

        return $trimmed;
    }

    /**
     * Returns true if the normalized encoding represents UTF-8 (or ASCII).
     */
    public static function isUtf8(?string $encoding): bool
    {
        $normalized = self::normalizeEncoding($encoding);
        return $normalized === 'UTF-8' || $normalized === 'ASCII';
    }

    /**
     * Convert any input string to valid, NFC-normalized UTF-8.
     *
     * @param string $text Input text
     * @param string|null $sourceEncoding Configured source encoding (e.g. 'cp1251', 'utf8mb4', 'auto')
     * @param bool $smartUtf8 If true, preserves strings that are already valid UTF-8 (useful for queries and syncDocument)
     * @param bool $normalizeNfc Normalize Unicode to NFC form (fixes macOS NFD decomposed Cyrillic/Latin)
     */
    public static function toUtf8(
        string $text,
        ?string $sourceEncoding = 'UTF-8',
        bool $smartUtf8 = false,
        bool $normalizeNfc = true
    ): string {
        if ($text === '') {
            return '';
        }

        // 1. Detect and handle Byte Order Marks (BOM) first
        $bomResult = self::handleBom($text);
        if ($bomResult !== null) {
            return self::sanitizeUtf8($bomResult, $normalizeNfc);
        }

        $encoding = self::normalizeEncoding($sourceEncoding);

        // 2. Fast path: pure printable ASCII without NUL bytes for ASCII-superset encodings
        if (
            ($encoding === 'auto' || isset(self::ASCII_SUPERSETS[$encoding]))
            && !str_contains($text, "\x00")
            && preg_match('/\A[\x01-\x7F]*\z/', $text) === 1
        ) {
            return $text;
        }

        // 3. Detect UTF-16 without BOM if NUL bytes appear in alternating pattern
        if ($encoding === 'auto' && str_contains($text, "\x00")) {
            $utf16 = self::detectBomlessUtf16($text);
            if ($utf16 !== null) {
                $converted = self::convertRaw($text, $utf16, 'UTF-8');
                return self::sanitizeUtf8($converted, $normalizeNfc);
            }
        }

        // 4. Smart UTF-8 check or explicit 'auto' / 'UTF-8'
        if ($encoding === 'UTF-8' || $encoding === 'ASCII') {
            return self::sanitizeUtf8($text, $normalizeNfc);
        }

        if (($smartUtf8 || $encoding === 'auto') && self::isValidUtf8($text)) {
            return self::sanitizeUtf8($text, $normalizeNfc);
        }

        // 5. Auto-detect encoding if requested
        if ($encoding === 'auto') {
            $detected = self::detectEncoding($text);
            if ($detected === 'UTF-8') {
                return self::sanitizeUtf8($text, $normalizeNfc);
            }
            $converted = self::convertRaw($text, $detected, 'UTF-8');
            return self::sanitizeUtf8($converted, $normalizeNfc);
        }

        // 6. Explicit conversion from configured source encoding
        $converted = self::convertRaw($text, $encoding, 'UTF-8');
        return self::sanitizeUtf8($converted, $normalizeNfc);
    }

    /**
     * Convert UTF-8 string to a target output encoding.
     */
    public static function fromUtf8(string $text, ?string $targetEncoding): string
    {
        if ($text === '' || self::isUtf8($targetEncoding)) {
            return $text;
        }

        $target = self::normalizeEncoding($targetEncoding);
        if ($target === 'auto' || $target === 'UTF-8' || $target === 'ASCII') {
            return $text;
        }

        return self::convertRaw($text, 'UTF-8', $target);
    }

    /**
     * Recursively convert all string values in an array of document fields to clean UTF-8.
     */
    public static function convertFieldsToUtf8(
        array $fields,
        ?string $sourceEncoding = 'UTF-8',
        bool $smartUtf8 = false,
        bool $normalizeNfc = true
    ): array {
        $result = [];
        foreach ($fields as $key => $value) {
            $utf8Key = is_string($key) ? self::toUtf8($key, $sourceEncoding, true, $normalizeNfc) : $key;
            if (is_string($value)) {
                $result[$utf8Key] = self::toUtf8($value, $sourceEncoding, $smartUtf8, $normalizeNfc);
            } elseif (is_array($value)) {
                $result[$utf8Key] = self::convertFieldsToUtf8($value, $sourceEncoding, $smartUtf8, $normalizeNfc);
            } else {
                $result[$utf8Key] = $value;
            }
        }
        return $result;
    }

    /**
     * Recursively convert all string values in an array of document fields from UTF-8 to output encoding.
     */
    public static function convertFieldsFromUtf8(array $fields, ?string $targetEncoding): array
    {
        if (self::isUtf8($targetEncoding) || self::normalizeEncoding($targetEncoding) === 'auto') {
            return $fields;
        }

        $result = [];
        foreach ($fields as $key => $value) {
            if (is_string($value)) {
                $result[$key] = self::fromUtf8($value, $targetEncoding);
            } elseif (is_array($value)) {
                $result[$key] = self::convertFieldsFromUtf8($value, $targetEncoding);
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /**
     * Detect encoding of an arbitrary byte string.
     * Uses BOM check, UTF-8 validity check, and heuristic scoring for legacy 8-bit encodings.
     */
    public static function detectEncoding(string $text, ?string $preferredFallback = null): string
    {
        if ($text === '') {
            return 'UTF-8';
        }

        // Check BOMs
        if (str_starts_with($text, "\x00\x00\xFE\xFF")) {
            return 'UTF-32BE';
        }
        if (str_starts_with($text, "\xFF\xFE\x00\x00")) {
            return 'UTF-32LE';
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            return 'UTF-8';
        }
        if (str_starts_with($text, "\xFE\xFF")) {
            return 'UTF-16BE';
        }
        if (str_starts_with($text, "\xFF\xFE")) {
            return 'UTF-16LE';
        }

        // Check BOM-less UTF-16
        if (str_contains($text, "\x00")) {
            $utf16 = self::detectBomlessUtf16($text);
            if ($utf16 !== null) {
                return $utf16;
            }
        }

        // Valid UTF-8 (includes pure ASCII)
        if (self::isValidUtf8($text)) {
            return 'UTF-8';
        }

        // If caller has a configured non-UTF-8 fallback encoding, prefer it for non-UTF-8 input
        if ($preferredFallback !== null) {
            $norm = self::normalizeEncoding($preferredFallback);
            if ($norm !== 'UTF-8' && $norm !== 'ASCII' && $norm !== 'auto') {
                return $norm;
            }
        }

        // Heuristic scoring across legacy single-byte Cyrillic & Western encodings
        $bestEncoding = 'Windows-1251';
        $bestScore = -INF;

        foreach (self::DEFAULT_DETECT_CANDIDATES as $candidate) {
            $decoded = self::convertRaw($text, $candidate, 'UTF-8');
            $score = self::scoreDecodedText($decoded);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestEncoding = $candidate;
            }
        }

        return $bestEncoding;
    }

    /**
     * Strict UTF-8 validation.
     */
    public static function isValidUtf8(string $text): bool
    {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($text, 'UTF-8');
        }
        return preg_match('//u', $text) === 1;
    }

    /**
     * Scrub invalid UTF-8 byte sequences, strip leading UTF-8 BOM, and normalize to Unicode NFC.
     */
    public static function sanitizeUtf8(string $text, bool $normalizeNfc = true): string
    {
        // Strip UTF-8 BOM if present
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        // Repair/drop malformed UTF-8 sequences so regex /u and json_encode never fail
        if (!self::isValidUtf8($text)) {
            if (function_exists('iconv')) {
                $cleaned = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
                if ($cleaned !== false) {
                    $text = $cleaned;
                }
            }
            if (!self::isValidUtf8($text) && function_exists('mb_scrub')) {
                $prevSub = mb_substitute_character();
                mb_substitute_character('none');
                $text = mb_scrub($text, 'UTF-8');
                mb_substitute_character($prevSub);
            }
        }

        // Normalize to NFC (e.g., macOS NFD 'и' + U+0306 => 'й', 'e' + U+0301 => 'é')
        if ($normalizeNfc && class_exists(\Normalizer::class)) {
            if (!\Normalizer::isNormalized($text, \Normalizer::FORM_C)) {
                $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);
                if ($normalized !== false) {
                    $text = $normalized;
                }
            }
        }

        return $text;
    }

    /**
     * Detect BOM, strip it, and convert the remaining payload to UTF-8 if a BOM was present.
     */
    private static function handleBom(string $text): ?string
    {
        if (str_starts_with($text, "\x00\x00\xFE\xFF")) {
            return self::convertRaw(substr($text, 4), 'UTF-32BE', 'UTF-8');
        }
        if (str_starts_with($text, "\xFF\xFE\x00\x00")) {
            return self::convertRaw(substr($text, 4), 'UTF-32LE', 'UTF-8');
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            return substr($text, 3);
        }
        if (str_starts_with($text, "\xFE\xFF")) {
            return self::convertRaw(substr($text, 2), 'UTF-16BE', 'UTF-8');
        }
        if (str_starts_with($text, "\xFF\xFE")) {
            return self::convertRaw(substr($text, 2), 'UTF-16LE', 'UTF-8');
        }
        return null;
    }

    /**
     * Heuristic detection for BOM-less UTF-16LE / UTF-16BE strings.
     */
    private static function detectBomlessUtf16(string $text): ?string
    {
        $len = strlen($text);
        if ($len < 4 || ($len % 2) !== 0) {
            return null;
        }

        $sampleLen = min($len, 200);
        $evenNulls = 0;
        $oddNulls = 0;

        for ($i = 0; $i < $sampleLen; $i += 2) {
            if ($text[$i] === "\x00") {
                $evenNulls++;
            }
            if ($text[$i + 1] === "\x00") {
                $oddNulls++;
            }
        }

        $pairs = $sampleLen / 2;
        if ($oddNulls > $pairs * 0.4 && $evenNulls < $pairs * 0.1) {
            return 'UTF-16LE';
        }
        if ($evenNulls > $pairs * 0.4 && $oddNulls < $pairs * 0.1) {
            return 'UTF-16BE';
        }

        return null;
    }

    /**
     * Convert raw string between encodings using mbstring, iconv, or intl UConverter.
     */
    private static function convertRaw(string $text, string $from, string $to): string
    {
        if (strcasecmp($from, $to) === 0) {
            return $text;
        }

        // 1. Try mb_convert_encoding when both encodings are supported by mbstring
        $mbFrom = self::resolveMbEncoding($from);
        $mbTo = self::resolveMbEncoding($to);

        if ($mbFrom !== null && $mbTo !== null && function_exists('mb_convert_encoding')) {
            try {
                $converted = @mb_convert_encoding($text, $mbTo, $mbFrom);
                if (is_string($converted)) {
                    return $converted;
                }
            } catch (\ValueError) {
                // Fall through to iconv / UConverter
            }
        }

        // 2. Try iconv (supports MACCYRILLIC, CP1250, CP852, exotic encodings)
        if (function_exists('iconv')) {
            $suffix = ($to === 'UTF-8') ? '//IGNORE' : '//TRANSLIT//IGNORE';
            $converted = @iconv($from, $to . $suffix, $text);
            if ($converted !== false) {
                return $converted;
            }
            // Retry without //TRANSLIT if iconv implementation rejects it
            $converted = @iconv($from, $to . '//IGNORE', $text);
            if ($converted !== false) {
                return $converted;
            }
        }

        // 3. Try ext-intl UConverter
        if (class_exists(\UConverter::class)) {
            $converted = @\UConverter::transcode($text, $to, $from);
            if (is_string($converted)) {
                return $converted;
            }
        }

        return $text;
    }

    /**
     * Resolve a canonical encoding name to an encoding supported by mbstring (cached).
     */
    private static function resolveMbEncoding(string $encoding): ?string
    {
        if (self::$mbEncodingsMap === null) {
            self::$mbEncodingsMap = [];
            if (function_exists('mb_list_encodings')) {
                static $skipDeprecated = [
                    'base64' => true,
                    'uuencode' => true,
                    'html-entities' => true,
                    'quoted-printable' => true,
                    'qprint' => true,
                    '7bit' => true,
                    '8bit' => true,
                ];
                foreach (mb_list_encodings() as $enc) {
                    $lower = strtolower($enc);
                    if (isset($skipDeprecated[$lower])) {
                        continue;
                    }
                    self::$mbEncodingsMap[$lower] = $enc;
                    if (function_exists('mb_encoding_aliases')) {
                        $aliases = @mb_encoding_aliases($enc);
                        if (is_array($aliases)) {
                            foreach ($aliases as $alias) {
                                self::$mbEncodingsMap[strtolower($alias)] = $enc;
                            }
                        }
                    }
                }
            }
        }

        return self::$mbEncodingsMap[strtolower($encoding)] ?? null;
    }

    /**
     * Score decoded UTF-8 text to distinguish between single-byte 8-bit encodings
     * (CP1251 vs KOI8-R vs KOI8-U vs CP866 vs Windows-1252 vs ISO-8859-5).
     */
    private static function scoreDecodedText(string $utf8): float
    {
        if (!self::isValidUtf8($utf8)) {
            return -1000.0;
        }

        $score = 0.0;
        $chars = preg_split('//u', $utf8, -1, PREG_SPLIT_NO_EMPTY);
        if (!$chars) {
            return 0.0;
        }

        // Common Russian/Ukrainian lowercase vowels & frequent consonants
        static $frequentCyrillic = [
            'о' => 1, 'е' => 1, 'а' => 1, 'и' => 1, 'н' => 1, 'т' => 1,
            'с' => 1, 'р' => 1, 'в' => 1, 'л' => 1, 'к' => 1, 'м' => 1,
            'д' => 1, 'п' => 1, 'у' => 1, 'я' => 1, 'і' => 1, 'ї' => 1, 'є' => 1,
        ];

        $prevScript = 'other'; // 'ascii_latin' | 'ext_latin' | 'cyr_lower' | 'cyr_upper' | 'other'

        foreach ($chars as $ch) {
            $cp = mb_ord($ch, 'UTF-8');

            if ($cp < 0x80) {
                $isAsciiLatin = ($cp >= 0x41 && $cp <= 0x5A) || ($cp >= 0x61 && $cp <= 0x7A);
                if ($isAsciiLatin) {
                    if ($prevScript === 'cyr_lower' || $prevScript === 'cyr_upper') {
                        // Mixing Cyrillic and ASCII Latin inside the same word (e.g. "Mьnchen") is a strong mismatch signal
                        $score -= 10.0;
                    } elseif ($prevScript === 'ext_latin') {
                        // Accented Latin followed by ASCII Latin (e.g. "München", "naïve") is natural
                        $score += 3.0;
                    }
                    $prevScript = 'ascii_latin';
                } else {
                    $prevScript = 'other';
                }
                continue;
            }

            // Replacement character or C1 control characters -> strong penalty
            if ($cp === 0xFFFD || ($cp >= 0x80 && $cp <= 0x9F)) {
                $score -= 10.0;
                $prevScript = 'other';
                continue;
            }

            // Box-drawing / block elements (common when CP1251/KOI8 is misread as CP866)
            if ($cp >= 0x2500 && $cp <= 0x259F) {
                $score -= 8.0;
                $prevScript = 'other';
                continue;
            }

            // Lowercase Russian/Ukrainian Cyrillic (а-я, ё, є, і, ї, ґ)
            if (($cp >= 0x0430 && $cp <= 0x044F) || $cp === 0x0451 || $cp === 0x0454 || $cp === 0x0456 || $cp === 0x0457 || $cp === 0x0491) {
                if ($prevScript === 'ascii_latin') {
                    $score -= 10.0;
                }
                $score += isset($frequentCyrillic[$ch]) ? 4.0 : 2.5;
                $prevScript = 'cyr_lower';
                continue;
            }

            // Uppercase Russian/Ukrainian Cyrillic (А-Я, Ё, Є, І, Ї, Ґ)
            if (($cp >= 0x0410 && $cp <= 0x042F) || $cp === 0x0401 || $cp === 0x0404 || $cp === 0x0406 || $cp === 0x0407 || $cp === 0x0490) {
                if ($prevScript === 'ascii_latin') {
                    $score -= 10.0;
                }
                // Uppercase after lowercase (or long runs of uppercase like KOI8-R misread as CP1251) is unnatural
                if ($prevScript === 'cyr_lower') {
                    $score -= 3.0;
                } elseif ($prevScript === 'cyr_upper') {
                    $score += 0.3;
                } else {
                    $score += 1.5;
                }
                $prevScript = 'cyr_upper';
                continue;
            }

            // Rare / archaic Cyrillic letters (Ђ, Ѓ, Љ, Њ, Ћ, Ќ, Ў, Џ etc.)
            if ($cp >= 0x0400 && $cp <= 0x04FF) {
                $score -= 3.0;
                $prevScript = 'other';
                continue;
            }

            // Common Western European accented Latin letters (à-ö, ø-ÿ)
            if (($cp >= 0x00E0 && $cp <= 0x00F6) || ($cp >= 0x00F8 && $cp <= 0x00FF)) {
                if ($prevScript === 'ascii_latin') {
                    $score += 3.0;
                } elseif ($prevScript === 'ext_latin') {
                    // Long runs of consecutive accented Latin letters (like Cyrillic misread as Latin1) are rare
                    $score -= 0.5;
                } else {
                    $score += 1.0;
                }
                $prevScript = 'ext_latin';
                continue;
            }
            if (($cp >= 0x00C0 && $cp <= 0x00D6) || ($cp >= 0x00D8 && $cp <= 0x00DE)) {
                $score += ($prevScript === 'ext_latin') ? -1.5 : 0.5;
                $prevScript = 'ext_latin';
                continue;
            }

            // Currency/punctuation (€, «, », —, –, №)
            if ($cp === 0x20AC || $cp === 0x00AB || $cp === 0x00BB || $cp === 0x2014 || $cp === 0x2013 || $cp === 0x2116) {
                $score += 1.0;
                $prevScript = 'other';
                continue;
            }

            $score -= 1.0;
            $prevScript = 'other';
        }

        return $score;
    }
}
