<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use Ryra\Core\Contracts\Session\SessionHandler;

/**
 * Keeps payloads in memory and counts what Session does with them.
 */
class ArraySessionHandler implements SessionHandler
{
    /** @var array<string, string> */
    public array $data = [];

    public int $reads = 0;

    public int $writes = 0;

    /** @var list<string> Values returned by the next reads, before $data is used. */
    public array $nextReads = [];

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $sessionId): string
    {
        $this->reads++;

        return $this->nextReads === [] ? ($this->data[$sessionId] ?? '') : \array_shift($this->nextReads);
    }

    public function write(string $sessionId, string $data): bool
    {
        $this->writes++;
        $this->data[$sessionId] = $data;

        return true;
    }

    public function destroy(string $sessionId): bool
    {
        unset($this->data[$sessionId]);

        return true;
    }

    public function gc(int $lifetime): int
    {
        return 0;
    }
}
