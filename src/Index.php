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

    public function addDocument(Document $doc, array $tokens, array $fieldsToIndex): void
    {
        $docId = $doc->getId();

        // Extract only the fields we want to index/store to save space
        $fieldsToStore = [];
        if (empty($fieldsToIndex)) {
            $fieldsToStore = $doc->getData();
        } else {
            foreach ($fieldsToIndex as $field) {
                $fieldsToStore[$field] = $doc->get($field);
            }
        }

        $termCounts = array_count_values($tokens);
        $length = count($tokens);

        $this->storage->storeDocument($this->collection, $docId, $fieldsToStore, $length);
        $this->storage->storeTermFrequencies($this->collection, $docId, $termCounts);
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
     * Retrieves postings for the term and any similar terms within the Levenshtein distance.
     */
    public function getFuzzyInvertedIndex(string $term, int $maxDistance = 0): array
    {
        $exactPostings = $this->storage->getPostingsList($this->collection, $term);

        if ($maxDistance <= 0) {
            return $exactPostings;
        }

        $similarTerms = $this->storage->findSimilarTerms($this->collection, $term, $maxDistance);

        // If the exact term was already in similar terms, it's fine, we merge everything
        $aggregatedPostings = [];

        foreach ($similarTerms as $simTerm) {
            $simPostings = $this->storage->getPostingsList($this->collection, $simTerm);
            foreach ($simPostings as $docId => $freq) {
                if (!isset($aggregatedPostings[$docId])) {
                    $aggregatedPostings[$docId] = 0;
                }
                $aggregatedPostings[$docId] += $freq;
            }
        }

        // Merge exact postings just in case the original term wasn't in the DB at all
        // but it might match partially (though conceptually findSimilarTerms should find all)
        foreach ($exactPostings as $docId => $freq) {
            if (!isset($aggregatedPostings[$docId])) {
                $aggregatedPostings[$docId] = $freq;
            }
        }

        return $aggregatedPostings;
    }

    public function getDocumentField(string|int $docId, ?string $field): mixed
    {
        $fields = $this->storage->getDocumentFields($this->collection, $docId);

        if ($field === null) {
            return $fields;
        }

        return $fields[$field] ?? null;
    }

    public function getTotalDocuments(): int
    {
        return $this->storage->getTotalDocuments($this->collection);
    }
}
