<?php

namespace Ryra\Core\Session;

use Ryra\Core\Date\Date;
use Ryra\Core\App;

class FileSessionHandler implements \Ryra\Core\Contracts\Session\ConcurrentSessionHandler
{
    public function __construct(
        protected App $app,
        protected string $path,
        protected int $minutes
    ) {}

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
        if ($this->isRevoked($sessionId)) {
            return '';
        }

        $path = $this->pathOf($sessionId);

        for ($attempt = 1; ; $attempt++) {
            $modifiedAt = $this->modifiedAt($path);
            if ($modifiedAt === null) {
                return '';
            }

            $idle = Date::now()->getTimestamp() - $modifiedAt;
            if ($idle > $this->minutes * 60) {
                return '';
            }

            if ($idle > $this->minutes * 30) {
                // Past half of its life: it must not expire while a long request is running.
                $this->touch($sessionId);
            }

            try {
                return file_get_contents($path);
            } catch (\ErrorException $e) {
                // Deleted by another request (login, logout, gc) since the check above, and maybe written again.
                if ($attempt === 3) {
                    throw $e;
                }
            }
        }
    }

    public function write(string $sessionId, string $data): bool
    {
        // Write to a temporary file and then rename (atomic): another request will read in parallel and you will see
        // old or new version, never read an empty file in the middle of recording.
        $this->ensureFolder();

        $path = $this->pathOf($sessionId);
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (file_put_contents($tmp, $data) === false) {
            return false;
        }

        if (!rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }

        // revoke() writes its mark first and then deletes: either it deletes this file, or the mark is already here.
        if ($this->isRevoked($sessionId)) {
            $this->delete($path);
            return false;
        }

        return true;
    }

    public function revoke(string $sessionId): bool
    {
        $this->ensureFolder();
        touch($this->markOf($sessionId));
        $this->delete($this->pathOf($sessionId));

        return true;
    }

    public function isRevoked(string $sessionId): bool
    {
        $modifiedAt = $this->modifiedAt($this->markOf($sessionId));

        return $modifiedAt !== null && Date::now()->getTimestamp() - $modifiedAt <= self::REVOKED_SECONDS;
    }

    protected function markOf(string $sessionId): string
    {
        return $this->pathOf($sessionId) . '.revoked';
    }

    protected function ensureFolder(): void
    {
        if (!is_dir($this->path)) {
            try {
                @mkdir($this->path, 0775, true);
            } catch (\ErrorException) {
                // Created by another request at the same time; any other problem shows up when writing.
            }
        }
    }

    public function touch(string $sessionId): bool
    {
        $path = $this->pathOf($sessionId);

        // touch() would create a file that another request has just deleted.
        if ($this->isRevoked($sessionId) || $this->modifiedAt($path) === null) {
            return false;
        }

        try {
            return @touch($path);
        } catch (\ErrorException) {
            return false;
        }
    }

    public function destroy(string $sessionId): bool
    {
        $this->delete($this->pathOf($sessionId));

        return true;
    }

    public function gc(int $lifetime): int
    {
        if (!is_dir($this->path)) {
            return 0;
        }

        $limit = Date::now()->getTimestamp() - $lifetime;
        $deletedSessions = 0;
        foreach (scandir($this->path) as $name) {
            $path = $this->pathOf($name);
            if ($name[0] === '.' || ($this->modifiedAt($path) ?? PHP_INT_MAX) > $limit) {
                continue;
            }
            $deletedSessions += (int) $this->delete($path);
        }
        return $deletedSessions;
    }

    /**
     * Null when the file does not exist, even if another request deletes it during the call.
     */
    protected function modifiedAt(string $path): ?int
    {
        // PHP keeps the last file status: another request may have just written or deleted this file.
        clearstatcache(true, $path);

        try {
            return @filemtime($path) ?: null;
        } catch (\ErrorException) {
            return null;
        }
    }

    /**
     * False when the file is already gone: two workers may delete the same session.
     */
    protected function delete(string $path): bool
    {
        try {
            return @unlink($path);
        } catch (\ErrorException) {
            // The framework's error handler converts @ errors to exceptions.
            return false;
        }
    }

    protected function pathOf(string $sessionId): string
    {
        return join_paths($this->path, $sessionId);
    }
}
