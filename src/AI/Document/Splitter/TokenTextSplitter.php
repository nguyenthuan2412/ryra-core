<?php

namespace Ryra\Core\AI\Document\Splitter;

/**
 * Crop by estimated number of tokens instead of number of characters.
 *
 * Used when you need to control the amount of context stuffed into the prompt, due to model limitations
 * calculated in tokens, not characters.
 *
 * Note: this is an estimate based on the character/token ratio, not counted by tokenizer
 * really. Vietnamese has accents so it costs more tokens than English - default is 3.5 characters at a time
 * token is a safe level for Vietnamese and English content. Need key numbers
 * For absolute accuracy, pass a separate counting function into CharacterTextSplitter.
 */
class TokenTextSplitter extends CharacterTextSplitter
{
    public function __construct(
        int $chunkTokens = 512,
        int $overlapTokens = 64,
        protected float $charsPerToken = 3.5,
        array $separators = self::DEFAULT_SEPARATORS,
    ) {
        parent::__construct(
            $chunkTokens,
            $overlapTokens,
            $separators,
            fn (string $text): int => $this->estimateTokens($text),
        );
    }

    public function estimateTokens(string $text): int
    {
        return (int) ceil(mb_strlen($text) / $this->charsPerToken);
    }
}
