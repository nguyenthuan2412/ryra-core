<?php

namespace Ryra\Core\Session;

use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\Date\Date;
use Ryra\Core\App;

class DatabaseSessionHandler implements \Ryra\Core\Contracts\Session\SessionHandler
{
    protected bool $exists = false;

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

        $this->exists = true;

        // "payload" is NOT NULL in the table this handler creates.
        return $this->expired($session) ? '' : (string) $session['payload'];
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
        $this->ensureTable();

        // One atomic insert-or-update: no read first, and no failed INSERT
        // (which would abort an open PostgreSQL transaction).
        $payload = $this->getDefaultPayload($data);
        $payload['id'] = $sessionId;

        $this->getQuery()->upsert($payload, ['id'], ['payload', 'last_activity', 'ip_address', 'user_agent']);

        return $this->exists = true;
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
        $this->ensureTable();

        return $this->getQuery()
            ->where('last_activity', '<=', $this->currentTime() - $lifetime)
            ->delete();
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
     * Create the session table when it is missing (once per worker), on
     * MySQL, PostgreSQL or SQLite.
     */
    protected function ensureTable(): void
    {
        PortableTable::ensure($this->connection, $this->table, [
            'id' => 'string:191',
            'payload' => 'text',
            'last_activity' => 'int',
            'ip_address' => 'string:45',
            'user_agent' => 'string:500',
        ], primary: ['id'], indexes: [['last_activity']]);
    }
    protected function getQuery(): Builder
    {
        return $this->connection->query()->from($this->table);
    }
}