<?php

namespace Ryra\Core\AI\Memory\Repository;

use Ryra\Core\AI\Message\Message;
use Ryra\Core\AI\Message\MessageFactory;
use Ryra\Core\Contracts\AI\ChatMemoryRepository;
use Ryra\Core\Contracts\Database\Connection;

/**
 * Save conversation history to database.
 *
 * Table needs to be created first:
 *
 *   CREATE TABLE ai_chat_messages (
 *       id              BIGINT       NOT NULL PRIMARY KEY,
 *       conversation_id VARCHAR(120) NOT NULL,
 *       position        INT          NOT NULL,
 *       role            VARCHAR(20)  NOT NULL,
 *       payload         JSON         NOT NULL,
 *       created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
 *       INDEX idx_ai_chat_conversation (conversation_id, position)
 *   );
 *
 * The id column uses Snowflake according to the project's general convention.
 */
class DatabaseChatMemoryRepository implements ChatMemoryRepository
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected Connection $connection,
        protected array $config = [],
    ) {}

    public function find(string $conversationId): array
    {
        $rows = $this->connection->select(
            sprintf('SELECT payload FROM %s WHERE conversation_id = ? ORDER BY position ASC', $this->table()),
            [$conversationId],
        );

        $messages = [];

        foreach ($rows as $row) {
            $payload = json_decode((string) ((array) $row)['payload'], true);

            if (is_array($payload)) {
                $messages[] = MessageFactory::fromArray($payload);
            }
        }

        return $messages;
    }

    public function save(string $conversationId, array $messages): void
    {
        $table = $this->table();

        // Overwrites the entire conversation: the sliding window may have truncated old turns,
        // should be inserted that does not reflect the current state.
        $this->connection->transaction(function () use ($conversationId, $messages, $table): void {
            $this->connection->delete(
                sprintf('DELETE FROM %s WHERE conversation_id = ?', $table),
                [$conversationId],
            );

            foreach (array_values($messages) as $position => $message) {
                $this->connection->insert(
                    sprintf(
                        'INSERT INTO %s (id, conversation_id, position, role, payload) VALUES (?, ?, ?, ?, ?)',
                        $table,
                    ),
                    [
                        $this->nextId(),
                        $conversationId,
                        $position,
                        $message->role()->value,
                        json_encode($message->toArray(), JSON_UNESCAPED_UNICODE),
                    ],
                );
            }
        });
    }

    public function delete(string $conversationId): void
    {
        $this->connection->delete(
            sprintf('DELETE FROM %s WHERE conversation_id = ?', $this->table()),
            [$conversationId],
        );
    }

    protected function nextId(): string
    {
        // Use Snowflake if the application has started, otherwise revert to uniqid
        // so that the repository can still run in testing.
        if (function_exists('app')) {
            try {
                return (string) app('snowflake')->id();
            } catch (\Throwable) {
                // No container yet - falls to lower branch.
            }
        }

        return (string) hexdec(substr(uniqid('', true), 0, 12));
    }

    protected function table(): string
    {
        return (string) ($this->config['table'] ?? 'ai_chat_messages');
    }
}
