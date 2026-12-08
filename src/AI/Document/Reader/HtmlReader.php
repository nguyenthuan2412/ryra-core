<?php

namespace Ryra\Core\AI\Document\Reader;

use DOMDocument;
use DOMXPath;
use Ryra\Core\AI\VectorStore\Document;

/**
 * Read the HTML file, remove the text and remove script/style/nav.
 */
class HtmlReader extends TextReader
{
    /**
     * Tags do not contain content that needs to be embedded.
     */
    protected const NOISE_TAGS = ['script', 'style', 'noscript', 'nav', 'footer', 'header'];

    public function read(): array
    {
        $html = $this->contents();

        $dom = new DOMDocument();
        // Real HTML almost always has syntax errors, setting off libxml's warnings.
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);

        foreach (static::NOISE_TAGS as $tag) {
            foreach (iterator_to_array($xpath->query("//{$tag}") ?: []) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $title = $xpath->query('//title')?->item(0)?->textContent;
        $text = $dom->textContent ?? '';

        // Collects extra white space created by HTML indentation.
        $text = trim((string) preg_replace('/\n{3,}/', "\n\n", (string) preg_replace('/[ \t]+/', ' ', $text)));

        return [new Document(
            $this->id(),
            $text,
            array_merge($this->baseMetadata(), array_filter(['title' => $title !== null ? trim($title) : null])),
        )];
    }
}
