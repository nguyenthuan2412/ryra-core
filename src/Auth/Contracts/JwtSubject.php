<?php

namespace Ryra\Core\Auth\Contracts;

/**
 * Allow models to customize claims when releasing JWT.
 */
interface JwtSubject
{
    /**
     * The value is included in the "sub" claim.
     */
    public function getJwtIdentifier(): string|int;

    /**
     * Custom claims are embedded in the token (email, name, role...).
     */
    public function getJwtCustomClaims(): array;
}
