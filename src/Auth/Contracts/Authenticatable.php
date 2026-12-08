<?php

namespace Ryra\Core\Auth\Contracts;

/**
 * Subjects can be authenticated (admin, tour guide, customer...).
 */
interface Authenticatable
{
    /**
     * The object's identifying column name (usually the primary key).
     */
    public function getAuthIdentifierName(): string;

    /**
     * The object's identifier value.
     */
    public function getAuthIdentifier(): mixed;

    /**
     * The column name contains the hashed password.
     */
    public function getAuthPasswordName(): string;

    /**
     * The password has been hashed.
     */
    public function getAuthPassword(): ?string;
}
