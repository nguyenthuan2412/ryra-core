<?php

namespace Ryra\Core\Session;

use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\Date\Date;
use Ryra\Core\App;

class DatabaseSessionHandler implements \Ryra\Core\Contracts\Session\ConcurrentSessionHandler
{
    protected const BINARY_PREFIX = 'base64:';

    /**
     * Payload of a revoked session. encode() never returns it: the part after the prefix is not base64.
     */
    protected const REVOKED = 'base64:*revoked*';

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
        if (is_null($session) || $session['payload'] === self::REVOKED || $this->expired($session)) {
            return '';
        }

        if ($this->currentTime() - ($session['last_activity'] ?? 0) > $this->minutes * 30) {
            // Past half of its life: it must not expire while a long request is running.
            $this->touch($sessionId);
        }

        // "payload" is NOT NULL in the table this handler creates.
        return $this->decode((string) $session['payload']);
    }

    /**
     * A text column refuses (or cuts) NUL bytes and invalid UTF-8, which serialize() writes
     * for private properties and binary strings.
     */
    protected function encode(string $data): string
    {
        $isText = mb_check_encoding($data, 'UTF-8')
            && !str_contains($data, "\0")
            && !str_starts_with($data, self::BINARY_PREFIX);

        return $isText ? $data : self::BINARY_PREFIX . base64_encode($data);
    }

    protected function decode(string $payload): string
    {
        return str_starts_with($payload, self::BINARY_PREFIX)
            ? base64_decode(substr($payload, strlen(self::BINARY_PREFIX)))
            : $payload;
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

        // Update and check in one query: a request that logs out at the same time must win.
        $payload = $this->getDefaultPayload($data);
        if ($this->updateActive($sessionId, $payload)) {
            return true;
        }

        $session = $this->getQuery()->find($sessionId);
        if (is_null($session) || ($session['payload'] === self::REVOKED && $this->expired($session))) {
            // One atomic insert-or-update: no failed INSERT (which would abort an open PostgreSQL transaction).
            $this->upsert($sessionId, $payload);

            return true;
        }

        // Revoked, created by another request since the first update, or unchanged: MySQL counts only
        // the rows that really change. Never upsert here, it would bring back a session revoked meanwhile.
        return $this->updateActive($sessionId, $payload) || !$this->isRevoked($sessionId);
    }

    public function touch(string $sessionId): bool
    {
        $this->ensureTable();

        // MySQL counts only the rows that really change: 0 may also be a second touch in the same second.
        return $this->updateActive($sessionId, ['last_activity' => $this->currentTime()])
            || !$this->isRevoked($sessionId);
    }

    public function revoke(string $sessionId): bool
    {
        $this->ensureTable();

        // The row expires, and is deleted by gc(), like any other session: after REVOKED_SECONDS.
        $this->upsert($sessionId, [
            'payload' => self::REVOKED,
            'last_activity' => $this->currentTime() - $this->minutes * 60 + self::REVOKED_SECONDS,
        ] + $this->getDefaultPayload(''));

        return true;
    }

    public function isRevoked(string $sessionId): bool
    {
        $this->ensureTable();
        $session = $this->getQuery()->find($sessionId);

        return !is_null($session) && $session['payload'] === self::REVOKED && !$this->expired($session);
    }

    protected function updateActive(string $sessionId, array $values): bool
    {
        return $this->getQuery()
            ->where('id', $sessionId)
            ->where('payload', '<>', self::REVOKED)
            ->update($values) > 0;
    }

    protected function upsert(string $sessionId, array $payload): void
    {
        $this->getQuery()->upsert(
            ['id' => $sessionId] + $payload,
            ['id'],
            ['payload', 'last_activity', 'ip_address', 'user_agent']
        );
    }

    /**
     * Get the default payload for the session.
     */
    protected function getDefaultPayload(string $data): array
    {
        return [
            'payload' => $this->encode($data),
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
        $this->ensureTable();
        $this->getQuery()->where('id', $sessionId)->delete();
        return true;
    }

    public function gc(int $lifetime): int
    {
        $this->ensureTable();

        $limit = $this->currentTime() - $lifetime;
        $ids = $this->getQuery()->where('last_activity', '<=', $limit)->pluck('id');
        $deletedSessions = 0;

        // Deleting by date locks a range of the index on MySQL, and deadlocks with the requests that save.
        foreach (array_chunk($ids->all(), 500) as $chunk) {
            $deletedSessions += $this->getQuery()
                ->whereIn('id', $chunk)
                ->where('last_activity', '<=', $limit)
                ->delete();
        }

        return $deletedSessions;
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