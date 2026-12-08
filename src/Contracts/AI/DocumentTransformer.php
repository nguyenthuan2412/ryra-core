<?php

namespace Ryra\Core\Contracts\AI;

use Ryra\Core\AI\VectorStore\Document;

interface DocumentTransformer
{
    /**
     * Transform document lists: shred, clean, add metadata...
     *
     * @param  array<int, Document> $documents
     * @return array<int, Document>
     */
    public function transform(array $documents): array;
}
