<?php

namespace PElastic\Storage;

interface StorageInterface
{
    /**
     * Initializes the storage structure (e.g., creating tables for a collection)
     */
    public function initialize(string $collection): void;

    /**
     * Completely clears all data for a given collection, resetting the index.
     */
    public function clear(string $collection): void;

    /**
     * Begin a transaction for batch indexing
     */
    public function beginTransaction(): void;

    /**
     * Commit the current transaction
     */
    public function commit(): void;

    /**
     * Store document metadata and fields
     */
    public function storeDocument(string $collection, string|int $docId, array $fields, int $length): void;

    /**
     * Store term frequencies for a document
     */
    public function storeTermFrequencies(string $collection, string|int $docId, array $termCounts): void;

    /**
     * Delete a document and its postings from the index (for delta updates)
     */
    public function deleteDocument(string $collection, string|int $docId): void;

    /**
     * Get the total number of indexed documents
     */
    public function getTotalDocuments(string $collection): int;

    /**
     * Get postings list (docId => frequency) for a specific term
     */
    public function getPostingsList(string $collection, string $term): array;

    /**
     * Retrieve stored fields for a document
     */
    public function getDocumentFields(string $collection, string|int $docId): ?array;

    /**
     * Find terms in the index that are within Levenshtein distance of the target term
     */
    public function findSimilarTerms(string $collection, string $term, int $maxDistance): array;
}
