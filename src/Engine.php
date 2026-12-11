<?php

namespace PElastic;

use PElastic\Encoding\EncodingConverter;
use PElastic\Search\FuzzyMatcher;
use PElastic\Source\SourceInterface;
use PElastic\Storage\StorageInterface;

class Engine
{
    private Index $index;
    private Tokenizer $tokenizer;
    private StorageInterface $storage;

    // BM25 ranking parameters (Elasticsearch defaults)
    private float $bm25K1;
    private float $bm25B;

    /** @var array<string, float> Optional field boost weights (0 = store only, do not tokenize) */
    private array $fieldWeights;

    private bool $prefixSearch;
    private int $minPrefixLength;
    private int $maxPrefixTerms;
    private bool $keyboardLayoutFallback;
    private string $matchMode;
    private ?string $queryCharset;
    private string $outputCharset;
    private int $batchSize;
    private bool $smartUtf8Source;

    /**
     * @param array $options Optional engine configuration:
     *   - bm25_k1 (float, default 1.2)
     *   - bm25_b (float, default 0.75)
     *   - field_weights (array<string, float>, default [])
     *   - prefix_search (bool, default true)
     *   - min_prefix_length (int, default 3)
     *   - max_prefix_terms (int, default 25)
     *   - keyboard_layout (bool, default true)
     *   - match_mode (string, default 'or'): 'or' | 'and'
     *   - query_charset (?string, default 'auto')
     *   - output_charset (string, default 'UTF-8')
     *   - batch_size (int, default 250)
     *   - smart_utf8_source (bool, default false)
     */
    public function __construct(
        Index $index,
        Tokenizer $tokenizer,
        StorageInterface $storage,
        array $options = []
    ) {
        $this->index = $index;
        $this->tokenizer = $tokenizer;
        $this->storage = $storage;

        $this->bm25K1 = max(0.0, (float) ($options['bm25_k1'] ?? 1.2));
        $this->bm25B = max(0.0, min(1.0, (float) ($options['bm25_b'] ?? 0.75)));
        $this->fieldWeights = $this->normalizeFieldWeights($options['field_weights'] ?? []);
        $this->prefixSearch = (bool) ($options['prefix_search'] ?? true);
        $this->minPrefixLength = max(2, (int) ($options['min_prefix_length'] ?? 3));
        $this->maxPrefixTerms = max(1, (int) ($options['max_prefix_terms'] ?? 25));
        $this->keyboardLayoutFallback = (bool) ($options['keyboard_layout'] ?? true);
        $this->matchMode = strtolower((string) ($options['match_mode'] ?? 'or')) === 'and' ? 'and' : 'or';
        $this->queryCharset = isset($options['query_charset']) ? (string) $options['query_charset'] : 'auto';
        $this->outputCharset = EncodingConverter::normalizeEncoding($options['output_charset'] ?? 'UTF-8');
        $this->batchSize = max(1, (int) ($options['batch_size'] ?? 250));
        $this->smartUtf8Source = (bool) ($options['smart_utf8_source'] ?? false);
    }

    /**
     * Index a single document (with UTF-8 normalization of stored fields and optional field weights).
     */
    public function indexDocument(array|object $data, string $idColumn = 'id', array $fieldsToIndex = []): string|int
    {
        $prepared = $this->prepareDocument($data, $idColumn, $fieldsToIndex, true);
        $this->index->addDocumentWeighted(
            $prepared['id'],
            $prepared['fields'],
            $prepared['terms'],
            $prepared['length']
        );

        return $prepared['id'];
    }

    /**
     * Indexes a document, overwriting/deleting any previous postings for it.
     * Useful for Delta Updates without rebuilding the whole index.
     */
    public function syncDocument(array|object $data, string $idColumn = 'id', array $fieldsToIndex = []): string|int
    {
        $docId = is_object($data) ? $data->$idColumn : $data[$idColumn];
        $docId = is_string($docId)
            ? EncodingConverter::toUtf8($docId, $this->tokenizer->getSourceEncoding(), true, true)
            : $docId;

        $startedTx = !$this->index->inTransaction();
        if ($startedTx) {
            $this->index->beginTransaction();
        }

        try {
            // Delete old entries to prevent stale legacy term postings
            $this->index->deleteDocument($docId);

            $prepared = $this->prepareDocument($data, $idColumn, $fieldsToIndex, true);
            $this->index->addDocumentWeighted(
                $prepared['id'],
                $prepared['fields'],
                $prepared['terms'],
                $prepared['length']
            );

            if ($startedTx) {
                $this->index->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx) {
                $this->index->rollBack();
            }
            throw $e;
        }

        return $prepared['id'];
    }

    /**
     * High-throughput batched indexing from a SourceInterface inside a safe transaction.
     */
    public function indexFromSource(SourceInterface $source, array $fieldsToIndex = [], bool $sync = false): int
    {
        $count = 0;
        $batch = [];
        $idColumn = $source->getIdColumn();

        $this->index->beginTransaction();

        try {
            foreach ($source->getDocuments() as $item) {
                $data = ($item instanceof Document) ? $item->getData() : (array) $item;
                $prepared = $this->prepareDocument($data, $idColumn, $fieldsToIndex, $this->smartUtf8Source);

                if ($sync) {
                    $this->index->deleteDocument($prepared['id']);
                }

                $batch[] = $prepared;
                $count++;

                if (count($batch) >= $this->batchSize) {
                    $this->index->addDocumentsBatch($batch);
                    $batch = [];
                }
            }

            if (!empty($batch)) {
                $this->index->addDocumentsBatch($batch);
            }

            $this->index->commit();
        } catch (\Throwable $e) {
            $this->index->rollBack();
            throw $e;
        }

        return $count;
    }

    /**
     * Okapi BM25 full-text search with exact > prefix > fuzzy ranking, multibyte Damerau-Levenshtein,
     * multi-term coordination boost, keyboard layout fallback, rich field filters, and output charset support.
     *
     * @param int|string $fuzziness Max edit distance (0, 1, 2) or 'auto'
     * @param array $filters Exact, IN-array, or operator filters (e.g. ['restaurant_id' => 10], ['price' => ['>=' => 50]])
     * @param array $searchOptions Per-query overrides: prefix_search, match_mode, keyboard_layout, query_charset, output_charset
     */
    public function search(
        string $query,
        string $returnField,
        int $limit = 10,
        int|string $fuzziness = 0,
        array $filters = [],
        array $searchOptions = []
    ): array {
        if ($limit <= 0) {
            return [];
        }

        $stats = $this->index->getCollectionStats();
        $totalDocs = $stats['total_docs'];
        if ($totalDocs === 0) {
            return [];
        }

        $avgDocLen = max(1.0, $stats['avg_length']);
        $prefixSearch = (bool) ($searchOptions['prefix_search'] ?? $this->prefixSearch);
        $matchMode = strtolower((string) ($searchOptions['match_mode'] ?? $this->matchMode)) === 'and' ? 'and' : 'or';
        $keyboardLayout = (bool) ($searchOptions['keyboard_layout'] ?? $this->keyboardLayoutFallback);
        $queryCharset = array_key_exists('query_charset', $searchOptions)
            ? $searchOptions['query_charset']
            : $this->queryCharset;
        $outputCharset = isset($searchOptions['output_charset'])
            ? EncodingConverter::normalizeEncoding((string) $searchOptions['output_charset'])
            : $this->outputCharset;

        $normalizedFilters = $this->normalizeFilters($filters, $queryCharset);

        // Filter-only search when query string is empty
        if (trim($query) === '') {
            if (empty($normalizedFilters)) {
                return [];
            }
            return $this->searchByFiltersOnly($returnField, $limit, $normalizedFilters, $outputCharset);
        }

        $queryTokens = array_values(array_unique($this->tokenizer->tokenizeQuery($query, $queryCharset)));
        $scores = !empty($queryTokens)
            ? $this->scoreQueryTokens($queryTokens, $totalDocs, $avgDocLen, $fuzziness, $prefixSearch, $matchMode)
            : [];

        // Keyboard layout fallback (e.g. user typed "rjvgjn" on EN layout instead of "компот")
        if (empty($scores) && $keyboardLayout) {
            $utf8Query = EncodingConverter::toUtf8(
                $query,
                ($queryCharset === null || strtolower($queryCharset) === 'auto') ? $this->tokenizer->getSourceEncoding() : $queryCharset,
                ($queryCharset === null || strtolower($queryCharset) === 'auto'),
                true
            );

            foreach (Transliterator::switchKeyboardLayout($utf8Query) as $altQuery) {
                $altTokens = array_values(array_unique($this->tokenizer->tokenizeQuery($altQuery, 'UTF-8')));
                if (empty($altTokens)) {
                    continue;
                }
                $altScores = $this->scoreQueryTokens($altTokens, $totalDocs, $avgDocLen, $fuzziness, $prefixSearch, $matchMode);
                if (!empty($altScores)) {
                    $scores = $altScores;
                    break;
                }
            }
        }

        if (empty($scores)) {
            return [];
        }

        return $this->hydrateAndFilterResults($scores, $returnField, $limit, $normalizedFilters, $outputCharset);
    }

    /**
     * Core BM25 scoring across exact, prefix, and fuzzy term variants in a single batched postings query.
     *
     * @param string[] $queryTokens Unique normalized query tokens
     * @return array<string, float> Sorted docId => score
     */
    private function scoreQueryTokens(
        array $queryTokens,
        int $totalDocs,
        float $avgDocLen,
        int|string $fuzziness,
        bool $prefixSearch,
        string $matchMode
    ): array {
        // Step 1: Expand each query token into weighted term variants (exact, prefix, fuzzy)
        $tokenVariants = [];
        $allCandidateTerms = [];

        foreach ($queryTokens as $qToken) {
            $variants = [$qToken => 1.0]; // Exact match always has maximum factor 1.0
            $qLen = mb_strlen($qToken, 'UTF-8');

            // Prefix matching (autocomplete / partial word forms)
            if ($prefixSearch && $qLen >= $this->minPrefixLength) {
                $prefixTerms = $this->index->findPrefixTerms($qToken, $this->maxPrefixTerms);
                foreach ($prefixTerms as $pTerm) {
                    $pLen = mb_strlen($pTerm, 'UTF-8');
                    $factor = max(0.35, min(0.75, 0.75 * ($qLen / max($qLen, $pLen))));
                    if (!isset($variants[$pTerm]) || $factor > $variants[$pTerm]) {
                        $variants[$pTerm] = $factor;
                    }
                }
            }

            // Multibyte Damerau-Levenshtein fuzzy matching
            $maxDist = FuzzyMatcher::resolveMaxDistance($fuzziness, $qLen);
            if ($maxDist > 0) {
                $similar = $this->index->findSimilarTermsWithDistance($qToken, $maxDist);
                foreach ($similar as $sTerm => $dist) {
                    // Strong typo decay (dist 1 -> 0.25, dist 2 -> 0.125) keeps exact matches ahead of fuzzy hits
                    $factor = ($dist === 0) ? 1.0 : (0.25 / $dist);
                    if (!isset($variants[$sTerm]) || $factor > $variants[$sTerm]) {
                        $variants[$sTerm] = $factor;
                    }
                }
            }

            $tokenVariants[$qToken] = $variants;
            foreach (array_keys($variants) as $vTerm) {
                $allCandidateTerms[$vTerm] = true;
            }
        }

        if (empty($allCandidateTerms)) {
            return [];
        }

        // Step 2: Fetch ALL postings + document lengths in ONE batched SQL query
        $postingsByTerm = $this->index->getPostingsForTerms(array_keys($allCandidateTerms));
        if (empty($postingsByTerm)) {
            return [];
        }

        // Step 3: Compute Okapi BM25 scores per query token using unified query-token IDF
        // (prevents rare fuzzy typos from outscoring exact matches!)
        $scores = [];
        $matchedTokenCounts = [];
        $k1 = $this->bm25K1;
        $b = $this->bm25B;

        foreach ($tokenVariants as $variants) {
            // For each doc matched by any variant of this query token, keep the best (factor * bm25Tf)
            $docBestTf = [];

            foreach ($variants as $vTerm => $factor) {
                if (empty($postingsByTerm[$vTerm])) {
                    continue;
                }

                foreach ($postingsByTerm[$vTerm] as $docId => $posting) {
                    $tf = $posting['frequency'];
                    $docLen = max(1, $posting['length']);

                    $bm25Tf = ($tf * ($k1 + 1.0)) / ($tf + $k1 * (1.0 - $b + $b * ($docLen / $avgDocLen)));
                    $weighted = $factor * $bm25Tf;

                    if (!isset($docBestTf[$docId]) || $weighted > $docBestTf[$docId]) {
                        $docBestTf[$docId] = $weighted;
                    }
                }
            }

            $docFreq = count($docBestTf);
            if ($docFreq === 0) {
                continue;
            }

            // Okapi BM25 smoothed IDF: strictly positive even when totalDocs == 1 or docFreq == totalDocs
            $effectiveDf = min($docFreq, $totalDocs);
            $idf = log(1.0 + (($totalDocs - $effectiveDf + 0.5) / ($effectiveDf + 0.5)));

            foreach ($docBestTf as $docId => $weightedTf) {
                $scores[$docId] = ($scores[$docId] ?? 0.0) + ($idf * $weightedTf);
                $matchedTokenCounts[$docId] = ($matchedTokenCounts[$docId] ?? 0) + 1;
            }
        }

        if (empty($scores)) {
            return [];
        }

        // Step 4: Apply match_mode ('and' vs 'or') and multi-term coordination boost
        $queryTokenCount = count($queryTokens);
        if ($queryTokenCount > 1) {
            foreach ($scores as $docId => $score) {
                $matched = $matchedTokenCounts[$docId] ?? 0;
                if ($matchMode === 'and' && $matched < $queryTokenCount) {
                    unset($scores[$docId]);
                    continue;
                }
                // Coordination boost: matching all query terms gets 1.0x, matching half gets 0.75x
                $coord = 0.5 + 0.5 * ($matched / $queryTokenCount);
                $scores[$docId] = $score * $coord;
            }
        }

        arsort($scores);
        return $scores;
    }

    /**
     * Prepare a document: convert all fields to clean NFC UTF-8, extract field-weighted terms & token length.
     *
     * @return array{id: string|int, fields: array, length: int, terms: array<string, float>}
     */
    private function prepareDocument(
        array|object $data,
        string $idColumn,
        array $fieldsToIndex,
        bool $smartUtf8
    ): array {
        $rawData = (array) $data;
        $docId = is_object($data) ? $data->$idColumn : $rawData[$idColumn];
        $sourceEncoding = $this->tokenizer->getSourceEncoding();

        if (is_string($docId)) {
            $docId = EncodingConverter::toUtf8($docId, $sourceEncoding, $smartUtf8, true);
        }

        // Parse field list and weights (supports both ['title', 'content'] and ['title' => 3.0, 'content' => 1.0])
        [$allowedFields, $inlineWeights] = $this->parseFieldsConfig($fieldsToIndex);
        $effectiveWeights = array_merge($this->fieldWeights, $inlineWeights);

        // Extract fields to store and convert ALL strings to clean UTF-8 so json_encode never fails
        $fieldsToStoreRaw = [];
        if (empty($allowedFields)) {
            $fieldsToStoreRaw = $rawData;
        } else {
            foreach ($allowedFields as $fieldName) {
                $fieldsToStoreRaw[$fieldName] = $rawData[$fieldName] ?? null;
            }
        }

        $fieldsToStore = EncodingConverter::convertFieldsToUtf8(
            $fieldsToStoreRaw,
            $sourceEncoding,
            $smartUtf8,
            true
        );

        // Tokenize each allowed string field with its weight (weight 0 = store-only filter field)
        $termWeights = [];
        $tokenLength = 0;

        foreach ($fieldsToStore as $field => $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }

            $weight = $effectiveWeights[$field] ?? 1.0;
            if ($weight <= 0.0) {
                continue;
            }

            // Already converted to NFC UTF-8 above -> pass 'UTF-8' override to avoid double conversion
            $tokens = $this->tokenizer->tokenize($value, 'UTF-8', false);
            $tokenLength += count($tokens);

            foreach ($tokens as $token) {
                $termWeights[$token] = ($termWeights[$token] ?? 0.0) + $weight;
            }
        }

        return [
            'id' => $docId,
            'fields' => $fieldsToStore,
            'length' => $tokenLength,
            'terms' => $termWeights,
        ];
    }

    /**
     * Batch-hydrate document fields for scored candidates, apply filters, and convert output charset if needed.
     *
     * @param array<string, float> $scores
     */
    private function hydrateAndFilterResults(
        array $scores,
        string $returnField,
        int $limit,
        array $normalizedFilters,
        string $outputCharset
    ): array {
        $docIds = array_keys($scores);
        $chunkSize = max($limit * 3, 50);
        $results = [];

        foreach (array_chunk($docIds, $chunkSize) as $idChunk) {
            $fieldsMap = $this->index->getDocumentsFields($idChunk);

            foreach ($idChunk as $docId) {
                $docFields = $fieldsMap[(string) $docId] ?? null;

                if (!empty($normalizedFilters)) {
                    if ($docFields === null || !$this->matchesFilters($docFields, $normalizedFilters)) {
                        continue;
                    }
                }

                $outputFields = ($docFields !== null)
                    ? EncodingConverter::convertFieldsFromUtf8($docFields, $outputCharset)
                    : null;

                $results[] = [
                    'id' => $docId,
                    'score' => round((float) $scores[$docId], 6),
                    'field_value' => $outputFields[$returnField] ?? null,
                    'fields' => $outputFields,
                ];

                if (count($results) >= $limit) {
                    return $results;
                }
            }
        }

        return $results;
    }

    /**
     * Support filter-only queries when search text is empty but filters are provided.
     */
    private function searchByFiltersOnly(
        string $returnField,
        int $limit,
        array $normalizedFilters,
        string $outputCharset
    ): array {
        $results = [];
        $offset = 0;
        $pageSize = max($limit * 4, 200);

        while (count($results) < $limit) {
            $ids = $this->index->getAllDocumentIds($pageSize, $offset);
            if (empty($ids)) {
                break;
            }

            $fieldsMap = $this->index->getDocumentsFields($ids);
            foreach ($ids as $docId) {
                $docFields = $fieldsMap[(string) $docId] ?? null;
                if ($docFields === null || !$this->matchesFilters($docFields, $normalizedFilters)) {
                    continue;
                }

                $outputFields = EncodingConverter::convertFieldsFromUtf8($docFields, $outputCharset);
                $results[] = [
                    'id' => $docId,
                    'score' => 1.0,
                    'field_value' => $outputFields[$returnField] ?? null,
                    'fields' => $outputFields,
                ];

                if (count($results) >= $limit) {
                    break;
                }
            }

            if (count($ids) < $pageSize) {
                break;
            }
            $offset += $pageSize;
        }

        return $results;
    }

    /**
     * Normalize filter keys/string values to UTF-8 NFC to ensure accurate matching across encodings.
     */
    private function normalizeFilters(array $filters, ?string $queryCharset): array
    {
        if (empty($filters)) {
            return [];
        }

        $isAuto = ($queryCharset === null || strtolower(trim($queryCharset)) === 'auto');
        $fallbackEncoding = $isAuto ? $this->tokenizer->getSourceEncoding() : $queryCharset;

        return EncodingConverter::convertFieldsToUtf8($filters, $fallbackEncoding, $isAuto, true);
    }

    /**
     * Evaluate exact, IN-list, and range/comparison filters against a document's stored fields.
     */
    private function matchesFilters(array $docFields, array $filters): bool
    {
        foreach ($filters as $key => $expected) {
            if (!array_key_exists($key, $docFields)) {
                return false;
            }

            $actual = $docFields[$key];

            // Operator map (e.g. ['>=' => 100, '<=' => 500]) vs IN-list (e.g. [10, 20, 30])
            if (is_array($expected)) {
                if ($this->isListArray($expected)) {
                    $found = false;
                    foreach ($expected as $item) {
                        if ($this->valuesEqual($actual, $item)) {
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        return false;
                    }
                } else {
                    foreach ($expected as $op => $val) {
                        $matched = match ($op) {
                            '=', '==' => $this->valuesEqual($actual, $val),
                            '!=', '<>' => !$this->valuesEqual($actual, $val),
                            '>' => ($actual !== null && $actual > $val),
                            '>=' => ($actual !== null && $actual >= $val),
                            '<' => ($actual !== null && $actual < $val),
                            '<=' => ($actual !== null && $actual <= $val),
                            'in' => is_array($val) && $this->valueInList($actual, $val),
                            'not_in' => is_array($val) && !$this->valueInList($actual, $val),
                            'contains' => is_string($actual) && is_string($val)
                                && str_contains(mb_strtolower($actual, 'UTF-8'), mb_strtolower($val, 'UTF-8')),
                            default => false,
                        };
                        if (!$matched) {
                            return false;
                        }
                    }
                }
            } else {
                if (!$this->valuesEqual($actual, $expected)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function valuesEqual(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }
        if (is_bool($actual) || is_bool($expected)) {
            return (bool) $actual === (bool) $expected;
        }
        return $actual == $expected;
    }

    private function valueInList(mixed $actual, array $list): bool
    {
        foreach ($list as $item) {
            if ($this->valuesEqual($actual, $item)) {
                return true;
            }
        }
        return false;
    }

    /**
     * PHP 8.0-compatible equivalent of array_is_list().
     */
    private function isListArray(array $arr): bool
    {
        if ($arr === []) {
            return true;
        }
        return array_keys($arr) === range(0, count($arr) - 1);
    }

    /**
     * Parse fields specification supporting both ['title', 'content'] and ['title' => 3.0, 'content' => 1.0].
     *
     * @return array{0: string[], 1: array<string, float>}
     */
    private function parseFieldsConfig(array $fieldsToIndex): array
    {
        $fields = [];
        $weights = [];

        foreach ($fieldsToIndex as $key => $val) {
            if (is_string($key)) {
                $fields[] = $key;
                $weights[$key] = (float) $val;
            } else {
                $fields[] = (string) $val;
            }
        }

        return [$fields, $weights];
    }

    /**
     * @return array<string, float>
     */
    private function normalizeFieldWeights(array $weights): array
    {
        $normalized = [];
        foreach ($weights as $field => $weight) {
            if (is_string($field)) {
                $normalized[$field] = (float) $weight;
            }
        }
        return $normalized;
    }
}
