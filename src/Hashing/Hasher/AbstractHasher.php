<?php

namespace Ryra\Core\Hashing\Hasher;

abstract class AbstractHasher
{
    abstract public function make(string $value, array $options = []): string;

    abstract public function needsRehash(string $hashedValue, array $options = []): bool;

    public function info(string $hashed): array
    {
        return \password_get_info($hashed);
    }

    /**
     * Any algorithm of password_hash() is accepted, so stored hashes keep working
     * after a change of driver; needsRehash() then tells to hash them again.
     */
    public function check(string $value, string $hashedValue): bool
    {
        return $hashedValue !== '' && \password_verify($value, $hashedValue);
    }
}
