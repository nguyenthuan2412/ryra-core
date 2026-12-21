<?php

namespace Ryra\Core\Hashing\Hasher;

use InvalidArgumentException;

class BcryptHasher extends AbstractHasher
{
    /** Bcrypt ignores the bytes after the 72nd. */
    public const int MAX_LENGTH = 72;

    public function __construct(protected int $rounds = PASSWORD_BCRYPT_DEFAULT_COST) {}

    /**
     * Hash the given value.
     *
     * @param array{rounds?: int, cost?: int} $options
     *
     * @throws InvalidArgumentException When the value is longer than 72 bytes
     */
    public function make(string $value, array $options = []): string
    {
        // Otherwise any value that begins with the same 72 bytes would match the hash.
        if (\strlen($value) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Bcrypt can only hash values of up to 72 bytes.');
        }

        return \password_hash($value, PASSWORD_BCRYPT, ['cost' => $this->cost($options)]);
    }

    /**
     * Check if the given hash has been hashed using the given options.
     */
    public function needsRehash(string $hashedValue, array $options = []): bool
    {
        return \password_needs_rehash($hashedValue, PASSWORD_BCRYPT, ['cost' => $this->cost($options)]);
    }

    public function setRounds(int $rounds): static
    {
        $this->rounds = $rounds;
        return $this;
    }

    /**
     * "cost" is the name of password_hash(), "rounds" the one of the config.
     */
    public function cost(array $options = []): int
    {
        return (int) ($options['rounds'] ?? $options['cost'] ?? $this->rounds);
    }
}
