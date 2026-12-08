<?php

namespace Ryra\Core\Contracts\AI;

use Ryra\Core\AI\Message\Message;

interface ChatMemory
{
    /**
     * Conversation history, truncated according to the policy of each memory method.
     *
     * @return array<int, Message>
     */
    public function messages(string $conversationId): array;

    /**
     * Record more speaking turns in history.
     */
    public function add(string $conversationId, Message ...$messages): void;

    /**
     * Delete the entire history of a conversation.
     */
    public function clear(string $conversationId): void;
}
