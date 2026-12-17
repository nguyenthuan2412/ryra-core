<?php

namespace Ryra\Core\Jwt\Blacklist;

use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Token;

/**
 * Revoked-token store (jti, expires_at) on MySQL, PostgreSQL or SQLite.
 */
class DatabaseBlacklist implements BlacklistInterface
{
    public function __construct(
        private Connection $connection,
        private string $table = 'jwt_blacklist',
    ) {
        PortableTable::ensure($connection, $table, [
            'jti' => 'string:64',
            'expires_at' => 'bigint',
        ], primary: ['jti'], indexes: [['expires_at']]);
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

        $this->query()->insertOrIgnore(['jti' => $jti, 'expires_at' => $exp]);
    }

    public function has(Token $token): bool
    {
        $jti = $token->identifiedBy();
        if ($jti === null) {
            return false;
        }

        return $this->query()
            ->where('jti', $jti)
            ->where('expires_at', '>', \time())
            ->exists();
    }

    /**
     * Remove entries whose token has expired anyway.
     */
    public function flush(): void
    {
        $this->query()->where('expires_at', '<=', \time())->delete();
    }

    private function query(): Builder
    {
        return $this->connection->table($this->table);
    }
}
