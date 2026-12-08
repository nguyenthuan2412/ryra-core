<?php

namespace Ryra\Core\Pagination;

class Cursor
{
    /**
     * @param array<string, mixed> $parameters Values ​​of columns used for ordering (keyed by alias).
     * @param bool $pointsToNextItems The cursor is pointing to the next page (true) or previous page (false).
     */
    public function __construct(
        protected array $parameters = [],
        protected bool $pointsToNextItems = true
    ) {}

    public function parameter(string $column): mixed
    {
        return $this->parameters[$column] ?? null;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function pointsToNextItems(): bool
    {
        return $this->pointsToNextItems;
    }

    public function pointsToPreviousItems(): bool
    {
        return !$this->pointsToNextItems;
    }

    /**
     * Encode the cursor into a URL-safe base64 string.
     */
    public function encode(): string
    {
        $payload = json_encode(array_merge($this->parameters, [
            '_pointsToNextItems' => $this->pointsToNextItems,
        ]));

        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));
    }

    /**
     * Decode the cursor string. Returns null if the string is empty or invalid.
     */
    public static function fromEncoded(?string $encoded): ?static
    {
        if (empty($encoded)) {
            return null;
        }

        $decoded = base64_decode(str_replace(['-', '_'], ['+', '/'], $encoded), true);
        if ($decoded === false) {
            return null;
        }

        $parameters = json_decode($decoded, true);
        if (!is_array($parameters) || !array_key_exists('_pointsToNextItems', $parameters)) {
            return null;
        }

        $pointsToNextItems = (bool) $parameters['_pointsToNextItems'];
        unset($parameters['_pointsToNextItems']);

        return new static($parameters, $pointsToNextItems);
    }

    public function __toString(): string
    {
        return $this->encode();
    }
}
