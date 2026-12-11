<?php

namespace PElastic\Storage;

interface StorageInterface
{
    /**
     * Initializes the storage structure (e.g., creating tables and indexes for a collection).
     */
    public function initialize(string $collection): void;

    /**
     * Completely clears all data for a given collection, resetting the index.
     */
    public function clear(string $collection): void;

    /**
     * Begin a transaction for batch indexing.
     */
    public function beginTransaction(): void;

    /**
     * Commit the current transaction.
     */
    public function commit(): void;

    /**
     * Roll back the current transaction if active.
     */
    public function rollBack(): void;

    /**
     * Returns true if a transaction is currently active.
     */
    public function inTransaction(): bool;

    /**
     * Store document metadata and fields.
     */
    public function storeDocument(string $collection, string|int $docId, array $fields, int $length): void;

    /**
     * Store term frequencies (int or weighted float) for a document.
     *
     * @param array<string, int|float> $termCounts
     */
    public function storeTermFrequencies(string $collection, string|int $docId, array $termCounts): void;

    /**
     * High-throughput batch storage of documents and their term frequencies.
     *
     * @param array<int, array{id: string|int, fields: array, length: int, terms: array<string, int|float>}> $documents
     */
    public function storeDocumentsBatch(string $collection, array $documents): void;

    /**
     * Delete a document and its postings from the index (for delta updates).
     */
    public function deleteDocument(string $collection, string|int $docId): void;

    /**
     * Get the total number of indexed documents.
     */
    public function getTotalDocuments(string $collection): int;

    /**
     * Get collection statistics for BM25 ranking in a single query.
     *
     * @return array{total_docs: int, avg_length: float}
     */
    public function getCollectionStats(string $collection): array;

    /**
     * Get postings list (docId => frequency) for a specific term.
     *
     * @return array<string, int|float>
     */
    public function getPostingsList(string $collection, string $term): array;

    /**
     * Batch fetch postings and document lengths for multiple terms in one query.
     *
     * @param string[] $terms
     * @return array<string, array<string, array{frequency: float, length: int}>>
     */
    public function getPostingsForTerms(string $collection, array $terms): array;

    /**
     * Retrieve stored fields for a single document.
     */
    public function getDocumentFields(string $collection, string|int $docId): ?array;

    /**
     * Batch retrieve stored fields for multiple documents in one query.
     *
     * @param array<int, string|int> $docIds
     * @return array<string, array>
     */
    public function getDocumentsFields(string $collection, array $docIds): array;

    /**
     * Retrieve document IDs for filter-only queries (paginated).
     *
     * @return string[]
     */
    public function getAllDocumentIds(string $collection, int $limit = 1000, int $offset = 0): array;

    /**
     * Find terms in the index that are within edit distance of the target term.
     *
     * @return string[]
     */
    public function findSimilarTerms(string $collection, string $term, int $maxDistance): array;

    /**
     * Find terms in the index within edit distance along with their exact UTF-8 Damerau-Levenshtein distances.
     *
     * @return array<string, int> Map of term => distance
     */
    public function findSimilarTermsWithDistance(string $collection, string $term, int $maxDistance): array;

    /**
     * Find terms in the index that strictly start with the given UTF-8 prefix (excluding exact match).
     *
     * @return string[]
     */
    public function findPrefixTerms(string $collection, string $prefix, int $limit = 50): array;
}
