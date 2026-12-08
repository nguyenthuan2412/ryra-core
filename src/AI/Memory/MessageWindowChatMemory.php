<?php

namespace Ryra\Core\AI\Memory;

use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\Message\AssistantMessage;
use Ryra\Core\AI\Message\Message;
use Ryra\Core\AI\Message\SystemMessage;
use Ryra\Core\AI\Message\ToolResultMessage;
use Ryra\Core\Contracts\AI\ChatMemory;
use Ryra\Core\Contracts\AI\ChatMemoryRepository;

/**
 * Only keep the N most recent speaking turns.
 *
 * Sending all of a long conversation will reach the context limit and waste money in vain.
 * The message system is always retained because it is the part that defines the assistant's role.
 *
 * The window is cropped so as not to miss the tool result: a message tool_result
 * If you lose the assistant's turn, your request to call the corresponding tool will be rejected by the provider.
 */
class MessageWindowChatMemory implements ChatMemory
{
    public function __construct(
        protected ChatMemoryRepository $repository,
        protected int $maxMessages = 20,
    ) {
        if ($maxMessages < 1) {
            throw new AIException("maxMessages must be at least 1, {$maxMessages} given.");
        }
    }

    public function messages(string $conversationId): array
    {
        return $this->repository->find($conversationId);
    }

    public function add(string $conversationId, Message ...$messages): void
    {
        if ($messages === []) {
            return;
        }

        $this->repository->save(
            $conversationId,
            $this->window([...$this->repository->find($conversationId), ...$messages]),
        );
    }

    public function clear(string $conversationId): void
    {
        $this->repository->delete($conversationId);
    }

    /**
     * @param  array<int, Message> $messages
     * @return array<int, Message>
     */
    protected function window(array $messages): array
    {
        $system = array_values(array_filter(
            $messages,
            static fn (Message $message): bool => $message instanceof SystemMessage,
        ));

        $conversation = array_values(array_filter(
            $messages,
            static fn (Message $message): bool => !$message instanceof SystemMessage,
        ));

        $limit = max(1, $this->maxMessages - count($system));

        if (count($conversation) > $limit) {
            $conversation = array_slice($conversation, -$limit);
            $conversation = $this->dropOrphanToolResults($conversation);
        }

        return [...$system, ...$conversation];
    }

    /**
     * Remove the tool_results at the top of the window to no longer have the corresponding assistant turn.
     *
     * @param  array<int, Message> $messages
     * @return array<int, Message>
     */
    protected function dropOrphanToolResults(array $messages): array
    {
        $known = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    $known[$call->id] = true;
                }
            }
        }

        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => !$message instanceof ToolResultMessage
                || isset($known[$message->toolCallId]),
        ));
    }
}
