<?php

namespace Ryra\Core\Hashing;

use Ryra\Core\Contracts\Config\Repository;
use Ryra\Core\Hashing\Hasher\Argon2IdHasher;
use Ryra\Core\Hashing\Hasher\ArgonHasher;
use Ryra\Core\Hashing\Hasher\BcryptHasher;
use Ryra\Core\Support\Manager;

class HashManager extends Manager
{
    public function __construct(protected Repository $config) {}

    public function createBcryptDriver(): BcryptHasher
    {
        return new BcryptHasher(
            $this->option('hashing.bcrypt.rounds', PASSWORD_BCRYPT_DEFAULT_COST)
        );
    }

    public function createArgonDriver(): ArgonHasher
    {
        return new ArgonHasher(
            $this->option('hashing.argon.memory_cost', $this->argonDefault('memory'), 'hashing.argon2i.memory_cost'),
            $this->option('hashing.argon.time_cost', $this->argonDefault('time'), 'hashing.argon2i.time_cost'),
            $this->option('hashing.argon.threads', $this->argonDefault('threads'), 'hashing.argon2i.threads')
        );
    }

    /**
     * Alias for the "argon2i" driver name.
     */
    public function createArgon2iDriver(): ArgonHasher
    {
        return $this->createArgonDriver();
    }

    public function createArgon2IdDriver(): Argon2IdHasher
    {
        return new Argon2IdHasher(
            $this->option('hashing.argon2_id.memory_cost', $this->argonDefault('memory'), 'hashing.argon2id.memory_cost'),
            $this->option('hashing.argon2_id.time_cost', $this->argonDefault('time'), 'hashing.argon2id.time_cost'),
            $this->option('hashing.argon2_id.threads', $this->argonDefault('threads'), 'hashing.argon2id.threads')
        );
    }

    public function getDefaultDriver(): string
    {
        return $this->config->get('hashing.default');
    }

    /**
     * Reads an integer option, falls back to an alias key and finally to a
     * hard default so a partial config never passes null into the hashers.
     */
    protected function option(string $key, int $default, ?string $alias = null): int
    {
        $value = $this->config->get($key);

        if ($value === null && $alias !== null) {
            $value = $this->config->get($alias);
        }

        return $value === null ? $default : (int) $value;
    }

    /**
     * Argon defaults from ext-hash, with sane fallbacks on builds without Argon2.
     */
    protected function argonDefault(string $name): int
    {
        return match ($name) {
            'memory' => defined('PASSWORD_ARGON2_DEFAULT_MEMORY_COST') ? PASSWORD_ARGON2_DEFAULT_MEMORY_COST : 65536,
            'time'   => defined('PASSWORD_ARGON2_DEFAULT_TIME_COST') ? PASSWORD_ARGON2_DEFAULT_TIME_COST : 4,
            default  => defined('PASSWORD_ARGON2_DEFAULT_THREADS') ? PASSWORD_ARGON2_DEFAULT_THREADS : 1,
        };
    }
}
