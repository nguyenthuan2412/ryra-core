<?php

namespace Ryra\Core\AI\Document\Reader;

use Ryra\Core\AI\VectorStore\Document;

/**
 * Read Markdown files.
 *
 * Default separation by title: each item becomes a separate document and carries it along
 * title name in metadata. This method gives much better search results than
 * Blind cut by length, because each item is usually already a complete semantic unit.
 */
class MarkdownReader extends TextReader
{
    /**
     * @param array<string, mixed> $metadata
     * @param int $splitLevel Header level used for separation (1 = "#", 2 = "##"). 0 = no separation.
     */
    public function __construct(
        string $path,
        array $metadata = [],
        protected int $splitLevel = 2,
    ) {
        parent::__construct($path, $metadata);
    }

    public function read(): array
    {
        $content = $this->contents();

        if ($this->splitLevel < 1) {
            return [new Document($this->id(), trim($content), $this->baseMetadata())];
        }

        $documents = [];

        foreach ($this->sections($content) as $index => $section) {
            if (trim($section['content']) === '') {
                continue;
            }

            $documents[] = new Document(
                sprintf('%s#%d', $this->id(), $index),
                trim($section['content']),
                array_merge($this->baseMetadata(), array_filter([
                    'heading' => $section['heading'],
                ], static fn (mixed $value): bool => $value !== null)),
            );
        }

        return $documents;
    }

    /**
     * @return array<int, array{heading: string|null, content: string}>
     */
    protected function sections(string $content): array
    {
        $marker = str_repeat('#', $this->splitLevel);
        $sections = [];
        $current = ['heading' => null, 'content' => ''];

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match('/^' . $marker . '\s+(.*)$/', $line, $matches) === 1) {
                if (trim($current['content']) !== '' || $current['heading'] !== null) {
                    $sections[] = $current;
                }

                // Keep the headline in the content so the model knows what item it's talking about.
                $current = ['heading' => trim($matches[1]), 'content' => $line . PHP_EOL];
                continue;
            }

            $current['content'] .= $line . PHP_EOL;
        }

        $sections[] = $current;

        return $sections;
    }
}
