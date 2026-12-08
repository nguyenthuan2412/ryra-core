<?php

namespace Ryra\Core\Contracts\AI;

use Ryra\Core\AI\VectorStore\Document;
use Ryra\Core\AI\VectorStore\SearchQuery;

interface VectorStore
{
    /**
     * Add (or overwrite by id) documents to the vector store.
     * Documents that do not yet have embedding will be embedded automatically.
     *
     * @param array<int, Document>|Document $documents
     * @param string|null $collection If left blank, use the default collection in config.
     */
    public function add(array|Document $documents, ?string $collection = null): void;

    /**
     * Delete documents by id list.
     *
     * @param array<int, string> $ids
     */
    public function delete(array $ids, ?string $collection = null): void;

    /**
     * Find documents closest to the query.
     *
     * @return array<int, Document> Sorted by similarity descending.
     */
    public function search(SearchQuery $query): array;

    /**
     * Delete all documents of a collection.
     */
    public function clear(?string $collection = null): void;
}
