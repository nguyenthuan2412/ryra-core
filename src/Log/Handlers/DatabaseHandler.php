<?php

namespace Ryra\Core\Log\Handlers;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Support\PortableTable;

/**
 * Writes log records to a table (created on first use) on MySQL,
 * PostgreSQL or SQLite.
 */
class DatabaseHandler extends AbstractProcessingHandler
{
    public function __construct(
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
        protected string $table = 'logs',
        protected ?string $connection = null,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        $connection = DB::connection($this->connection);

        PortableTable::ensure($connection, $this->table, [
            'id' => 'id',
            'instance' => 'string:255',
            'message' => 'text',
            'channel' => 'string:255',
            'level' => 'int',
            'level_name' => 'string:20',
            'context' => 'text',
            'created_at' => 'timestamp',
        ], indexes: [['created_at']]);

        $connection->table($this->table)->insert([
            'instance' => (string) gethostname(),
            'message' => $record->message,
            'channel' => $record->channel,
            'level' => $record->level->value,
            'level_name' => $record->level->getName(),
            'context' => json_encode($record->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'created_at' => $record->datetime->format('Y-m-d H:i:s'),
        ]);
    }
}
