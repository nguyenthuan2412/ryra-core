<?php

namespace Ryra\Core\AI\Document\Splitter;

use Ryra\Core\AI\VectorStore\Document;
use Ryra\Core\Contracts\AI\DocumentTransformer;

/**
 * Cut long documents into small pieces before embedding.
 *
 * This step is mandatory: embedding an entire long file into a vector will do
 * Dilute semantics, search is almost useless. Small paragraphs also help with context
 * Stuff it into the prompt more compactly.
 */
abstract class TextSplitter implements DocumentTransformer
{
    public function transform(array $documents): array
    {
        $chunks = [];

        foreach ($documents as $document) {
            $pieces = $this->splitText($document->content);
            $total = count($pieces);

            foreach ($pieces as $index => $piece) {
                $chunks[] = new Document(
                    // Keep in touch with the original document to trace back to the source.
                    sprintf('%s#%d', $document->id, $index),
                    $piece,
                    array_merge($document->metadata, [
                        'parent_id' => $document->id,
                        'chunk_index' => $index,
                        'chunk_total' => $total,
                    ]),
                );
            }
        }

        return $chunks;
    }

    /**
     * @return array<int, string>
     */
    abstract public function splitText(string $text): array;
}
