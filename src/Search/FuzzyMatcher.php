<?php

namespace PElastic\Search;

/**
 * Multibyte-safe (UTF-8) Damerau-Levenshtein fuzzy matcher and prefix range helper.
 */
class FuzzyMatcher
{
    /**
     * Computes UTF-8 character-level Damerau-Levenshtein (OSA) distance with early-exit pruning.
     * Returns ($maxDistance + 1) immediately if the actual distance exceeds $maxDistance.
     *
     * Handles insertions, deletions, substitutions, and adjacent character transpositions (cost = 1)
     * accurately for all Unicode scripts (Cyrillic, Ukrainian, Latin, Greek, Arabic, CJK, etc.).
     */
    public static function distance(string $a, string $b, ?int $maxDistance = null): int
    {
        if ($a === $b) {
            return 0;
        }

        // Fast ASCII check vs UTF-8 codepoint split
        $isAscii = (preg_match('/[\x80-\xFF]/', $a) === 0 && preg_match('/[\x80-\xFF]/', $b) === 0);

        if ($isAscii) {
            $lenA = strlen($a);
            $lenB = strlen($b);
        } else {
            $charsA = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY);
            $charsB = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);
            if ($charsA === false || $charsB === false) {
                return ($maxDistance !== null) ? $maxDistance + 1 : PHP_INT_MAX;
            }
            $lenA = count($charsA);
            $lenB = count($charsB);
        }

        if ($lenA === 0) {
            return $lenB;
        }
        if ($lenB === 0) {
            return $lenA;
        }

        if ($maxDistance !== null && abs($lenA - $lenB) > $maxDistance) {
            return $maxDistance + 1;
        }

        // Convert ASCII strings to indexed arrays for unified O(N*M) / banded DP
        if ($isAscii) {
            $charsA = str_split($a);
            $charsB = str_split($b);
        }

        // Strip common prefix and common suffix to shrink the DP matrix dramatically
        $start = 0;
        $minLen = min($lenA, $lenB);
        while ($start < $minLen && $charsA[$start] === $charsB[$start]) {
            $start++;
        }

        $endA = $lenA - 1;
        $endB = $lenB - 1;
        while ($endA >= $start && $endB >= $start && $charsA[$endA] === $charsB[$endB]) {
            $endA--;
            $endB--;
        }

        $m = $endA - $start + 1;
        $n = $endB - $start + 1;

        if ($m === 0) {
            return $n;
        }
        if ($n === 0) {
            return $m;
        }

        // Quick check for single substitution or adjacent transposition
        if ($m === 1 && $n === 1) {
            return 1;
        }
        if ($m === 2 && $n === 2 && $charsA[$start] === $charsB[$start + 1] && $charsA[$start + 1] === $charsB[$start]) {
            return 1;
        }

        $inf = ($maxDistance !== null) ? $maxDistance + 1 : ($m + $n + 1);

        // Maintain only 3 rows: prevPrevRow (i-2), prevRow (i-1), currRow (i)
        $prevPrevRow = [];
        $prevRow = range(0, $n);

        for ($i = 1; $i <= $m; $i++) {
            $currRow = array_fill(0, $n + 1, $inf);
            $currRow[0] = $i;

            // Banded column range when maxDistance is bounded
            $colStart = ($maxDistance !== null) ? max(1, $i - $maxDistance) : 1;
            $colEnd = ($maxDistance !== null) ? min($n, $i + $maxDistance) : $n;

            $rowMin = $currRow[0];
            $charA = $charsA[$start + $i - 1];
            $prevCharA = ($i > 1) ? $charsA[$start + $i - 2] : null;

            for ($j = $colStart; $j <= $colEnd; $j++) {
                $charB = $charsB[$start + $j - 1];
                $cost = ($charA === $charB) ? 0 : 1;

                $val = min(
                    $prevRow[$j] + 1,          // deletion
                    $currRow[$j - 1] + 1,      // insertion
                    $prevRow[$j - 1] + $cost   // substitution
                );

                // Adjacent transposition (Damerau-Levenshtein OSA)
                if (
                    $i > 1 && $j > 1
                    && $charA === $charsB[$start + $j - 2]
                    && $prevCharA === $charB
                ) {
                    $transCost = $prevPrevRow[$j - 2] + 1;
                    if ($transCost < $val) {
                        $val = $transCost;
                    }
                }

                $currRow[$j] = $val;
                if ($val < $rowMin) {
                    $rowMin = $val;
                }
            }

            if ($maxDistance !== null && $rowMin > $maxDistance) {
                return $maxDistance + 1;
            }

            $prevPrevRow = $prevRow;
            $prevRow = $currRow;
        }

        return $prevRow[$n];
    }

    /**
     * Resolve effective max edit distance given fuzziness config (int or 'auto') and token character length.
     */
    public static function resolveMaxDistance(int|string $fuzziness, int $termLength): int
    {
        if (is_string($fuzziness)) {
            $mode = strtolower(trim($fuzziness));
            if ($mode === 'auto') {
                if ($termLength <= 2) {
                    return 0;
                }
                if ($termLength <= 5) {
                    return 1;
                }
                return 2;
            }
            $fuzziness = (int) $fuzziness;
        }

        if ($fuzziness <= 0 || $termLength <= 2) {
            return 0;
        }

        // For 3-character words, distance >= 2 would match almost any short word
        if ($termLength === 3) {
            return min($fuzziness, 1);
        }

        return min($fuzziness, max(1, $termLength - 2));
    }

    /**
     * Compute the exclusive upper bound UTF-8 string for B-tree prefix range scans:
     * `term >= $prefix AND term < $upperBound`.
     */
    public static function nextPrefixBound(string $prefix): ?string
    {
        if ($prefix === '') {
            return null;
        }

        $chars = preg_split('//u', $prefix, -1, PREG_SPLIT_NO_EMPTY);
        if (!$chars) {
            return null;
        }

        for ($i = count($chars) - 1; $i >= 0; $i--) {
            $cp = mb_ord($chars[$i], 'UTF-8');
            if ($cp === false) {
                return null;
            }

            if ($cp < 0x10FFFF) {
                $nextCp = $cp + 1;
                // Skip invalid UTF-16 surrogate code point range
                if ($nextCp >= 0xD800 && $nextCp <= 0xDFFF) {
                    $nextCp = 0xE000;
                }
                $chars[$i] = mb_chr($nextCp, 'UTF-8');
                return implode('', array_slice($chars, 0, $i + 1));
            }
        }

        return null;
    }
}
