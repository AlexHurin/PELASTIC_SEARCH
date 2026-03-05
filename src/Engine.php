<?php

namespace PElastic;

use PElastic\Source\SourceInterface;
use PElastic\Storage\StorageInterface;

class Engine
{
    private Index $index;
    private Tokenizer $tokenizer;
    private StorageInterface $storage;

    public function __construct(Index $index, Tokenizer $tokenizer, StorageInterface $storage)
    {
        $this->index = $index;
        $this->tokenizer = $tokenizer;
        $this->storage = $storage;
    }

    /**
     * Index a single document
     */
    public function indexDocument(array|object $data, string $idColumn = 'id', array $fieldsToIndex = []): string|int
    {
        $docId = is_object($data) ? $data->$idColumn : $data[$idColumn];
        $document = new Document($docId, (array) $data);

        $allTokens = $this->extractTokens($document, $fieldsToIndex);
        $this->index->addDocument($document, $allTokens, $fieldsToIndex);

        return $docId;
    }

    /**
     * Indexes a document, overwriting/deleting any previous postings for it.
     * This is useful for Delta Updates without rebuilding the whole index.
     */
    public function syncDocument(array|object $data, string $idColumn = 'id', array $fieldsToIndex = []): string|int
    {
        $docId = is_object($data) ? $data->$idColumn : $data[$idColumn];

        // First delete old entries to prevent duplicate legacy term counts
        $this->index->deleteDocument($docId);

        $document = new Document($docId, (array) $data);
        $allTokens = $this->extractTokens($document, $fieldsToIndex);
        $this->index->addDocument($document, $allTokens, $fieldsToIndex);

        return $docId;
    }

    /**
     * Helper to extract tokens from specified fields
     */
    private function extractTokens(Document $doc, array $fieldsToIndex): array
    {
        $allTokens = [];
        $data = $doc->getData();
        foreach ($data as $field => $value) {
            if (empty($fieldsToIndex) || in_array($field, $fieldsToIndex)) {
                if (is_string($value)) {
                    $tokens = $this->tokenizer->tokenize($value);
                    $allTokens = array_merge($allTokens, $tokens);
                }
            }
        }
        return $allTokens;
    }

    public function indexFromSource(SourceInterface $source, array $fieldsToIndex = [], bool $sync = false): int
    {
        $count = 0;
        $this->index->beginTransaction();

        try {
            foreach ($source->getDocuments() as $item) {
                // If it's a Document, extract its raw data array so indexDocument handles it as an array
                $data = ($item instanceof Document) ? $item->getData() : (array) $item;

                if ($sync) {
                    $this->syncDocument($data, $source->getIdColumn(), $fieldsToIndex);
                } else {
                    $this->indexDocument($data, $source->getIdColumn(), $fieldsToIndex);
                }
                $count++;
            }
            $this->index->commit();
        } catch (\Exception $e) {
            throw $e;
        }

        return $count;
    }

    /**
     * Basic TF-IDF search, now with optional fuzziness and field filtering
     */
    public function search(string $query, string $returnField, int $limit = 10, int $fuzziness = 0, array $filters = []): array
    {
        $queryTokens = $this->tokenizer->tokenize($query);
        $scores = [];
        $totalDocs = $this->index->getTotalDocuments();

        if ($totalDocs === 0) {
            return [];
        }

        foreach ($queryTokens as $token) {
            // Get postings list for the exact term, or fuzzy matches combined
            $postingList = $this->index->getFuzzyInvertedIndex($token, $fuzziness);
            $docFreq = count($postingList);

            if ($docFreq === 0)
                continue;

            $idf = log($totalDocs / $docFreq, 10);

            foreach ($postingList as $docId => $termFreq) {
                $tf = $termFreq;

                if (!isset($scores[$docId])) {
                    $scores[$docId] = 0;
                }

                $scores[$docId] += $tf * $idf;
            }
        }

        arsort($scores);

        $results = [];
        $count = 0;
        foreach ($scores as $docId => $score) {
            // Fetch all stored fields for the document
            $docFields = $this->index->getDocumentField($docId, null); // We need a way to get all fields

            // Apply exact match filters
            $match = true;
            if (!empty($filters) && $docFields) {
                foreach ($filters as $filterKey => $filterValue) {
                    if (!isset($docFields[$filterKey]) || $docFields[$filterKey] != $filterValue) {
                        $match = false;
                        break;
                    }
                }
            }

            if (!$match)
                continue;

            if ($count >= $limit)
                break;

            $results[] = [
                'id' => $docId,
                'score' => $score,
                'field_value' => $docFields[$returnField] ?? null,
                'fields' => $docFields // return all fields for convenience
            ];
            $count++;
        }

        return $results;
    }
}
