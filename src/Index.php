<?php

namespace PElastic;

use PElastic\Storage\StorageInterface;

class Index
{
    private StorageInterface $storage;
    private string $collection;

    public function __construct(StorageInterface $storage, string $collection = 'default')
    {
        $this->storage = $storage;
        $this->collection = $collection;
    }

    public function getCollection(): string
    {
        return $this->collection;
    }

    public function initialize(): void
    {
        $this->storage->initialize($this->collection);
    }

    public function beginTransaction(): void
    {
        $this->storage->beginTransaction();
    }

    public function commit(): void
    {
        $this->storage->commit();
    }

    public function rollBack(): void
    {
        $this->storage->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->storage->inTransaction();
    }

    /**
     * Store a single document with unweighted token list (backward-compatible API).
     */
    public function addDocument(Document $doc, array $tokens, array $fieldsToIndex): void
    {
        $docId = $doc->getId();
        $fieldsToStore = $this->extractStoredFields($doc, $fieldsToIndex);

        $termCounts = array_count_values($tokens);
        $length = count($tokens);

        $this->storage->storeDocument($this->collection, $docId, $fieldsToStore, $length);
        $this->storage->storeTermFrequencies($this->collection, $docId, $termCounts);
    }

    /**
     * Store a single document with pre-computed (possibly field-weighted) term frequencies.
     *
     * @param array<string, int|float> $termWeights
     */
    public function addDocumentWeighted(
        string|int $docId,
        array $fieldsToStore,
        array $termWeights,
        int $tokenLength
    ): void {
        $this->storage->storeDocument($this->collection, $docId, $fieldsToStore, $tokenLength);
        $this->storage->storeTermFrequencies($this->collection, $docId, $termWeights);
    }

    /**
     * Store a batch of documents in bulk for high-throughput indexing.
     *
     * @param array<int, array{id: string|int, fields: array, length: int, terms: array<string, int|float>}> $documents
     */
    public function addDocumentsBatch(array $documents): void
    {
        $this->storage->storeDocumentsBatch($this->collection, $documents);
    }

    public function deleteDocument(string|int $docId): void
    {
        $this->storage->deleteDocument($this->collection, $docId);
    }

    /**
     * Retrieves postings for the exact term.
     */
    public function getInvertedIndex(string $term): array
    {
        return $this->storage->getPostingsList($this->collection, $term);
    }

    /**
     * Retrieves postings for the term and any similar terms within the edit distance.
     * Uses batched postings retrieval (eliminates N+1 queries).
     */
    public function getFuzzyInvertedIndex(string $term, int $maxDistance = 0): array
    {
        if ($maxDistance <= 0) {
            return $this->storage->getPostingsList($this->collection, $term);
        }

        $similarTerms = $this->storage->findSimilarTerms($this->collection, $term, $maxDistance);
        $termsToFetch = array_values(array_unique(array_merge([$term], $similarTerms)));
        $batchPostings = $this->storage->getPostingsForTerms($this->collection, $termsToFetch);

        $aggregatedPostings = [];
        foreach ($batchPostings as $postings) {
            foreach ($postings as $docId => $entry) {
                if (!isset($aggregatedPostings[$docId])) {
                    $aggregatedPostings[$docId] = 0;
                }
                $aggregatedPostings[$docId] += $entry['frequency'];
            }
        }

        return $aggregatedPostings;
    }

    /**
     * Batch fetch postings and document lengths for multiple terms in one query.
     *
     * @param string[] $terms
     * @return array<string, array<string, array{frequency: float, length: int}>>
     */
    public function getPostingsForTerms(array $terms): array
    {
        return $this->storage->getPostingsForTerms($this->collection, $terms);
    }

    /**
     * @return array<string, int> Map of term => edit distance
     */
    public function findSimilarTermsWithDistance(string $term, int $maxDistance): array
    {
        return $this->storage->findSimilarTermsWithDistance($this->collection, $term, $maxDistance);
    }

    /**
     * @return string[]
     */
    public function findPrefixTerms(string $prefix, int $limit = 50): array
    {
        return $this->storage->findPrefixTerms($this->collection, $prefix, $limit);
    }

    public function getDocumentField(string|int $docId, ?string $field): mixed
    {
        $fields = $this->storage->getDocumentFields($this->collection, $docId);

        if ($field === null) {
            return $fields;
        }

        return $fields[$field] ?? null;
    }

    /**
     * Batch fetch stored fields for multiple document IDs in one query.
     *
     * @param array<int, string|int> $docIds
     * @return array<string, array>
     */
    public function getDocumentsFields(array $docIds): array
    {
        return $this->storage->getDocumentsFields($this->collection, $docIds);
    }

    /**
     * @return string[]
     */
    public function getAllDocumentIds(int $limit = 1000, int $offset = 0): array
    {
        return $this->storage->getAllDocumentIds($this->collection, $limit, $offset);
    }

    public function getTotalDocuments(): int
    {
        return $this->storage->getTotalDocuments($this->collection);
    }

    /**
     * @return array{total_docs: int, avg_length: float}
     */
    public function getCollectionStats(): array
    {
        return $this->storage->getCollectionStats($this->collection);
    }

    private function extractStoredFields(Document $doc, array $fieldsToIndex): array
    {
        if (empty($fieldsToIndex)) {
            return $doc->getData();
        }

        $fieldsToStore = [];
        foreach ($fieldsToIndex as $key => $val) {
            $fieldName = is_string($key) ? $key : (string) $val;
            $fieldsToStore[$fieldName] = $doc->get($fieldName);
        }
        return $fieldsToStore;
    }
}
