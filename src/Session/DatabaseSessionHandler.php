<?php

namespace Ryra\Core\Session;

use Ryra\Core\Database\Query\QueryException;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Connection;
use Ryra\Core\Date\Date;
use Ryra\Core\App;

class DatabaseSessionHandler implements \Ryra\Core\Contracts\Session\SessionHandler
{
    protected bool $exists = false;

    /** Is the table guaranteed to exist in this worker (only CREATE TABLE once/worker). */
    protected static array $ensured = [];

    public function __construct(
        protected Connection $connection,
        protected string $table,
        protected int $minutes,
        protected App $app
    ) {}

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $sessionId): string|false
    {
        $this->ensureTable();
        $session = $this->getQuery()->find($sessionId);
        if (is_null($session)) {
            return '';
        }

        if ($this->expired($session)) {
            $this->exists = true;

            return '';
        }

        if (isset($session['payload'])) {
            $this->exists = true;
            return $session['payload'];
        }

        return '';
    }

    /**
     * Determine if the session is expired.
     */
    protected function expired(array $session): bool
    {
        return isset($session['last_activity']) &&
            $session['last_activity'] < Date::now()->subMinutes($this->minutes)->getTimestamp();
    }

    public function write(string $sessionId, string $data): bool
    {
        $payload = $this->getDefaultPayload($data);

        if (!$this->exists) {
            $this->read($sessionId);
        }

        if ($this->exists) {
            $this->performUpdate($sessionId, $payload);
        } else {
            $this->performInsert($sessionId, $payload);
        }

        return $this->exists = true;
    }

    /**
     * Perform an insert operation on the session ID.
     */
    protected function performInsert($sessionId, $payload)
    {
        try {
            $payload['id'] = $sessionId;
            return $this->getQuery()->insert($payload);
        } catch (QueryException $e) {
            $this->performUpdate($sessionId, $payload);
        }
    }

    /**
     * Perform an update operation on the session ID.
     */
    protected function performUpdate(string $sessionId, array $payload): int
    {
        return $this->getQuery()->where('id', $sessionId)->update($payload);
    }

    /**
     * Get the default payload for the session.
     */
    protected function getDefaultPayload($data): array
    {
        return [
            'payload' => $data,
            'last_activity' => $this->currentTime(),
            'ip_address' => $this->ipAddress(),
            'user_agent' => $this->userAgent(),
        ];
    }

    /**
     * Get the current system time as a UNIX timestamp.
     */
    protected function currentTime(): int
    {
        return Date::now()->getTimestamp();
    }

    public function destroy(string $sessionId): bool
    {
        $this->getQuery()->where('id', $sessionId)->delete();
        return true;
    }

    public function gc(int $lifetime): int
    {
        return $this->getQuery()
            ->where('last_activity', $this->currentTime() - $lifetime, '<=')->delete();
    }

    /**
     * Get the IP address for the current request.
     */
    protected function ipAddress(): string
    {
        return $this->app->get('request')->ip();
    }

    /**
     * Get the user agent for the current request.
     */
    protected function userAgent(): string
    {
        return substr((string) $this->app->get('request')->header('User-Agent'), 0, 500);
    }

    /**
     * Create your own session table if you don't have one (like Installer's CREATE TABLE IF NOT EXISTS) for the DB driver
     * Can be used even without running builder:install. Runs only once/worker/table.
     */
    protected function ensureTable(): void
    {
        $table = $this->tableName();
        $key = ($this->connection->getPrefix() ?? '') . '|' . $table;
        if (isset(self::$ensured[$key])) {
            return;
        }

        $this->connection->statement(
            "CREATE TABLE IF NOT EXISTS `{$table}` (
                `id` VARCHAR(191) NOT NULL,
                `payload` LONGTEXT NOT NULL,
                `last_activity` INT NOT NULL,
                `ip_address` VARCHAR(45) NOT NULL,
                `user_agent` VARCHAR(500) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_sessions_last_activity` (`last_activity`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        self::$ensured[$key] = true;
    }

    /** Table name to which the connection prefix is ​​applied; only for safe characters (trusted config). */
    protected function tableName(): string
    {
        $table = ($this->connection->getPrefix() ?? '') . $this->table;

        return preg_match('/^[A-Za-z0-9_]+$/', $table) ? $table : 'sessions';
    }

    protected function getQuery(): Builder
    {
        return $this->connection->query()->from($this->table);
    }
}