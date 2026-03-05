<?php

namespace PElastic\Source;

interface SourceInterface
{
    /**
     * Should yield arrays or objects representing documents.
     * Implementing this as a Generator allows for reading large tables without loading them entirely into memory.
     *
     * @return \Generator
     */
    public function getDocuments(): \Generator;

    /**
     * Gets the name of the identifier column in the source data.
     */
    public function getIdColumn(): string;
}
