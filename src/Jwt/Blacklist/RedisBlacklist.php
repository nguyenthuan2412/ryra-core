<?php

namespace Ryra\Core\Jwt\Blacklist;

use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Token;
use Ryra\Core\Redis\Connections\Connection;

class RedisBlacklist implements BlacklistInterface
{
    private const PREFIX = 'jwt:blacklist:';

    /**
     * @param Connection|\Closure(): Connection $redis A closure is called on every use: with a pool,
     *                                                 each coroutine must take its own connection.
     */
    public function __construct(private Connection|\Closure $redis) {}

    private function redis(): Connection
    {
        return $this->redis instanceof \Closure ? ($this->redis)() : $this->redis;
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

        $ttl = $exp - time();
        if ($ttl <= 0) {
            return; // Token has expired, no need to blacklist
        }

        $this->redis()->setex(self::PREFIX . $jti, $ttl, '1');
    }

    public function has(Token $token): bool
    {
        $jti = $token->identifiedBy();
        if ($jti === null) {
            return false;
        }

        return $this->redis()->exists(self::PREFIX . $jti);
    }

    public function flush(): void
    {
        $redis = $this->redis();
        $cursor = null;

        while (($keys = $redis->scan($cursor, self::PREFIX . '*', 100)) !== false) {
            $redis->del(...$keys);
        }
    }

}
