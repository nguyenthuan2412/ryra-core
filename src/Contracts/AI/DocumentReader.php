<?php

namespace Ryra\Core\Contracts\AI;

use Ryra\Core\AI\VectorStore\Document;

interface DocumentReader
{
    /**
     * Reads the data source and returns the raw, uncut list of documents.
     *
     * @return array<int, Document>
     */
    public function read(): array;
}
