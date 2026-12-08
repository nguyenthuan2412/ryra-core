<?php

namespace Ryra\Core\AI\Memory\Repository;

use Ryra\Core\Contracts\AI\ChatMemoryRepository;

/**
 * Save history in progress. Lost when worker restarts - for use only
 * test or short conversation within a request.
 */
class InMemoryChatMemoryRepository implements ChatMemoryRepository
{
    /**
     * @var array<string, array<int, \Ryra\Core\AI\Message\Message>>
     */
    protected array $conversations = [];

    public function find(string $conversationId): array
    {
        return $this->conversations[$conversationId] ?? [];
    }

    public function save(string $conversationId, array $messages): void
    {
        $this->conversations[$conversationId] = array_values($messages);
    }

    public function delete(string $conversationId): void
    {
        unset($this->conversations[$conversationId]);
    }

    /**
     * @return array<int, string>
     */
    public function conversations(): array
    {
        return array_keys($this->conversations);
    }
}
