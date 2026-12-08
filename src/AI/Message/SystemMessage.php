<?php

namespace Ryra\Core\AI\Message;

class SystemMessage extends Message
{
    public function __construct(
        string $content = '',
        /**
         * Mark this block for the provider to cache (Anthropic prompt caching).
         * Only works with supporting drivers, other drivers will be ignored.
         */
        public readonly bool $cacheable = false,
    ) {
        parent::__construct($content);
    }

    public function role(): Role
    {
        return Role::System;
    }

    public function cache(bool $cacheable = true): static
    {
        return new static($this->content, $cacheable);
    }

    public function toArray(): array
    {
        return [
            ...parent::toArray(),
            'cacheable' => $this->cacheable,
        ];
    }
}
