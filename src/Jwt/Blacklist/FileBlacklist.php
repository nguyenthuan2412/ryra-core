<?php

namespace Ryra\Core\Jwt\Blacklist;

use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Token;

/**
 * Revoked tokens in a JSON file { jti: exp }, shared by the workers of one machine.
 */
class FileBlacklist implements BlacklistInterface
{
    private string $path;

    public function __construct(string $storagePath = '')
    {
        $this->path = rtrim($storagePath ?: \sys_get_temp_dir(), '/') . '/jwt_blacklist.json';
    }

    public function add(Token $token): void
    {
        $jti = $token->identifiedBy();
        if ($jti === null) {
            throw new JWTException('Token must have a JTI claim to be blacklisted.');
        }

        $exp = $token->expiresAt();
        if ($exp === null) {
            throw new JWTException('Token must have an expiration time to be blacklisted.');
        }

        if ($exp <= \time()) {
            return;
        }

        $this->update(static function (array $data) use ($jti, $exp): array {
            $data[$jti] = $exp;

            return $data;
        });
    }

    public function has(Token $token): bool
    {
        $jti = $token->identifiedBy();
        if ($jti === null || !\is_file($this->path)) {
            return false;
        }

        $data = $this->locked(LOCK_SH, fn ($file): array => $this->read($file));

        // Expired entries are left to flush(): rewriting here would slow every request down.
        return isset($data[$jti]) && $data[$jti] > \time();
    }

    /**
     * Remove entries whose token has expired anyway.
     */
    public function flush(): void
    {
        $now = \time();
        $this->update(static fn (array $data): array => \array_filter($data, static fn ($exp) => $exp > $now));
    }

    /**
     * Read, change and write under one lock: another worker cannot lose the change.
     *
     * @param \Closure(array): array $change
     */
    private function update(\Closure $change): void
    {
        $this->locked(LOCK_EX, function ($file) use ($change): void {
            $json = \json_encode($change($this->read($file)));
            \ftruncate($file, 0);
            \rewind($file);
            \fwrite($file, $json);
            \fflush($file);
        });
    }

    private function locked(int $lock, \Closure $callback): mixed
    {
        $directory = \dirname($this->path);

        if (!\is_dir($directory) && !@\mkdir($directory, 0775, true) && !\is_dir($directory)) {
            throw new JWTException("The blacklist directory [$directory] cannot be created.");
        }

        $file = @\fopen($this->path, 'c+');

        if ($file === false) {
            throw new JWTException("The blacklist file [{$this->path}] cannot be opened.");
        }

        try {
            \flock($file, $lock);

            return $callback($file);
        } finally {
            \flock($file, LOCK_UN);
            \fclose($file);
        }
    }

    /**
     * @param resource $file
     */
    private function read($file): array
    {
        \rewind($file);
        $data = \json_decode((string) \stream_get_contents($file), true);

        return \is_array($data) ? $data : [];
    }
}
