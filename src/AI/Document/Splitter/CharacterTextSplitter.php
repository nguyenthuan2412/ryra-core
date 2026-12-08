<?php

namespace Ryra\Core\AI\Document\Splitter;

use Ryra\Core\AI\Exceptions\AIException;

/**
 * Cut by character but prioritize keeping the text structure intact.
 *
 * Recursive algorithm: try separating by paragraph first, if any paragraph is still too long
 * Move down and separate by line, then by sentence, then by word. Thanks to this, sections are cut out rarely
 * interrupted in the middle of a sentence like a hard cut to length.
 *
 * Adjacent paragraphs partially overlap (overlap) so that the sentence lies at the zero boundary
 * lost context.
 */
class CharacterTextSplitter extends TextSplitter
{
    /**
     * Priority order: paragraph -> line break -> sentence -> clause -> word -> character.
     */
    public const DEFAULT_SEPARATORS = ["\n\n", "\n", '. ', ', ', ' ', ''];

    /**
     * @var callable(string):int
     */
    protected $lengthFunction;

    /**
     * @param array<int, string>          $separators
     * @param (callable(string):int)|null $lengthFunction How to measure length, default character count.
     */
    public function __construct(
        protected int $chunkSize = 1000,
        protected int $chunkOverlap = 200,
        protected array $separators = self::DEFAULT_SEPARATORS,
        ?callable $lengthFunction = null,
    ) {
        if ($chunkSize < 1) {
            throw new AIException("chunkSize must be greater than 0, {$chunkSize} given.");
        }

        if ($chunkOverlap < 0 || $chunkOverlap >= $chunkSize) {
            throw new AIException(
                "chunkOverlap ({$chunkOverlap}) must be between 0 and chunkSize ({$chunkSize})."
            );
        }

        $this->lengthFunction = $lengthFunction ?? static fn (string $text): int => mb_strlen($text);
    }

    public function splitText(string $text): array
    {
        $text = trim($text);

        return $text === '' ? [] : $this->split($text, $this->separators);
    }

    /**
     * @param  array<int, string> $separators
     * @return array<int, string>
     */
    protected function split(string $text, array $separators): array
    {
        [$separator, $remaining] = $this->pickSeparator($text, $separators);

        $pieces = $separator === ''
            ? mb_str_split($text)
            : explode($separator, $text);

        $chunks = [];
        $pending = [];

        foreach ($pieces as $piece) {
            if ($this->length($piece) <= $this->chunkSize) {
                $pending[] = $piece;
                continue;
            }

            // Merge pending sections before diving into too long paragraphs.
            if ($pending !== []) {
                array_push($chunks, ...$this->merge($pending, $separator));
                $pending = [];
            }

            $chunks = $remaining === []
                // There was no way to separate it: it was better to keep the length intact than to cut out the words.
                ? [...$chunks, $piece]
                : [...$chunks, ...$this->split($piece, $remaining)];
        }

        if ($pending !== []) {
            array_push($chunks, ...$this->merge($pending, $separator));
        }

        return array_values(array_filter($chunks, static fn (string $chunk): bool => trim($chunk) !== ''));
    }

    /**
     * Select the smallest separator that still appears in the text.
     *
     * @param  array<int, string> $separators
     * @return array{0: string, 1: array<int, string>}
     */
    protected function pickSeparator(string $text, array $separators): array
    {
        foreach ($separators as $index => $separator) {
            if ($separator === '' || str_contains($text, $separator)) {
                return [$separator, array_slice($separators, $index + 1)];
            }
        }

        return ['', []];
    }

    /**
     * Join small pieces into segments close to the chunkSize ceiling, keeping the overlap at the top
     * next paragraph.
     *
     * @param  array<int, string> $pieces
     * @return array<int, string>
     */
    protected function merge(array $pieces, string $separator): array
    {
        $chunks = [];
        $current = [];

        foreach ($pieces as $piece) {
            $candidate = [...$current, $piece];

            if ($current !== [] && $this->length(implode($separator, $candidate)) > $this->chunkSize) {
                $chunks[] = implode($separator, $current);
                $current = $this->tailForOverlap($current, $separator);
                $candidate = [...$current, $piece];
            }

            $current = $candidate;
        }

        if ($current !== []) {
            $chunks[] = implode($separator, $current);
        }

        return $chunks;
    }

    /**
     * Keep the tail of the section you just latched as an overlap for the next section.
     *
     * @param  array<int, string> $pieces
     * @return array<int, string>
     */
    protected function tailForOverlap(array $pieces, string $separator): array
    {
        if ($this->chunkOverlap === 0) {
            return [];
        }

        $tail = [];

        // Work backwards from the end until you have the desired amount of overlap.
        foreach (array_reverse($pieces) as $piece) {
            $candidate = [$piece, ...$tail];

            if ($tail !== [] && $this->length(implode($separator, $candidate)) > $this->chunkOverlap) {
                break;
            }

            $tail = $candidate;

            if ($this->length(implode($separator, $tail)) >= $this->chunkOverlap) {
                break;
            }
        }

        return $tail;
    }

    protected function length(string $text): int
    {
        return ($this->lengthFunction)($text);
    }
}
