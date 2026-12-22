<?php

namespace Ryra\Core\RateLimit\Contracts;

/**
 * A driver that runs an algorithm on its server as one atomic script (Redis: Lua), instead of
 * reading the data, deciding in PHP and writing it back.
 */
interface ScriptDriver
{
    /**
     * Run $lua with KEYS[1] = the stored key of $key and ARGV = $args; returns its reply.
     */
    public function script(string $lua, string $key, array $args): array;
}
