<?php

namespace Ryra\Core\AI\Document\Reader;

use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\VectorStore\Document;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Read text in PDF files.
 *
 * The project does not have a library available to extract text from PDF (dompdf only creates PDF, does not read it),
 * So this reader tries in turn:
 *
 *   1. smalot/pdfparser if installed (composer require smalot/pdfparser)
 *   2. poppler's pdftotext command if available on the device
 *
 * If there isn't one then an explicit error is reported instead of returning empty content - because of the warehouse
 * An empty document receiving vector will fail silently, making it difficult to trace the cause.
 */
class PdfReader extends TextReader
{
    /**
     * @param array<string, mixed> $metadata
     * @param bool $perPage Separate each page into a separate document.
     */
    public function __construct(
        string $path,
        array $metadata = [],
        protected bool $perPage = false,
    ) {
        parent::__construct($path, $metadata);
    }

    public function read(): array
    {
        if (!is_file($this->path)) {
            throw new AIException(sprintf('Document file not found: "%s".', $this->path));
        }

        $pages = $this->extract();

        if (!$this->perPage) {
            $text = trim(implode(PHP_EOL . PHP_EOL, $pages));

            if ($text === '') {
                throw new AIException(sprintf(
                    'Can\'t peel any words from "%s". Most likely this is a PDF scanned image, which needs OCR first.',
                    $this->path,
                ));
            }

            return [new Document($this->id(), $text, $this->baseMetadata())];
        }

        $documents = [];

        foreach ($pages as $index => $page) {
            if (trim($page) === '') {
                continue;
            }

            $documents[] = new Document(
                sprintf('%s#%d', $this->id(), $index),
                trim($page),
                array_merge($this->baseMetadata(), ['page' => $index + 1]),
            );
        }

        return $documents;
    }

    /**
     * @return array<int, string>
     */
    protected function extract(): array
    {
        if (class_exists(Parser::class)) {
            return $this->extractWithParser();
        }

        if ($this->hasPdftotext()) {
            return $this->extractWithPdftotext();
        }

        throw new AIException(
            'There is no PDF reader. Run "composer require smalot/pdfparser" '
            . 'Or install poppler-utils to get the pdftotext command.'
        );
    }

    /**
     * @return array<int, string>
     */
    protected function extractWithParser(): array
    {
        try {
            $pdf = (new Parser())->parseFile($this->path);

            return array_map(
                static fn (object $page): string => $page->getText(),
                $pdf->getPages(),
            );
        } catch (Throwable $e) {
            throw new AIException(
                sprintf('Unable to parse PDF "%s": %s', $this->path, $e->getMessage()),
                previous: $e,
            );
        }
    }

    /**
     * @return array<int, string>
     */
    protected function extractWithPdftotext(): array
    {
        $output = [];
        $status = 0;

        // -layout retains the table layout, making it easier to read and understand.
        exec(sprintf('pdftotext -layout %s -', escapeshellarg($this->path)), $output, $status);

        if ($status !== 0) {
            throw new AIException(sprintf('pdftotext failed on "%s".', $this->path));
        }

        // The form feed character is the page break of pdftotext.
        return explode("\f", implode(PHP_EOL, $output));
    }

    protected function hasPdftotext(): bool
    {
        $output = [];
        $status = 0;

        exec('command -v pdftotext 2>/dev/null', $output, $status);

        return $status === 0 && $output !== [];
    }
}
