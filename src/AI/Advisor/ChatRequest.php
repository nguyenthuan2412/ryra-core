<?php

namespace Ryra\Core\AI\Advisor;

use Ryra\Core\AI\ChatOptions;
use Ryra\Core\AI\Message\Message;
use Ryra\Core\AI\Message\SystemMessage;
use Ryra\Core\AI\Message\UserMessage;
use Ryra\Core\AI\Prompt;

/**
 * The request is on its way to the model. Advisor is allowed to edit directly.
 */
class ChatRequest
{
    /**
     * @param array<string, mixed> $context Place for advisors to transmit data to each other.
     */
    public function __construct(
        public Prompt $prompt,
        public ChatOptions $options,
        public array $context = [],
    ) {}

    /**
     * Latest user question - what advisor RAG needs to find documents.
     */
    public function lastUserMessage(): ?UserMessage
    {
        foreach (array_reverse($this->prompt->messages()) as $message) {
            if ($message instanceof UserMessage) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Insert system instructions at the top, before every conversation.
     */
    public function prependSystem(string $content): static
    {
        return $this->replaceMessages([
            new SystemMessage($content),
            ...$this->prompt->messages(),
        ]);
    }

    /**
     * Insert history in the middle: after the system part, before the current turn.
     *
     * @param array<int, Message> $history
     */
    public function prependHistory(array $history): static
    {
        if ($history === []) {
            return $this;
        }

        return $this->replaceMessages([
            ...$this->prompt->systemMessages(),
            ...$history,
            ...$this->prompt->conversation(),
        ]);
    }

    /**
     * @param array<int, Message> $messages
     */
    public function replaceMessages(array $messages): static
    {
        $this->prompt = new Prompt($messages);

        return $this;
    }

    public function withContext(string $key, mixed $value): static
    {
        $this->context[$key] = $value;

        return $this;
    }

    public function context(string $key, mixed $default = null): mixed
    {
        return $this->context[$key] ?? $default;
    }
}
