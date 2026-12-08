<?php

namespace Ryra\Core\Auth\Contracts;

use Ryra\Core\Auth\Exception\AuthenticationException;

interface Guard
{
    /**
     * Guard name being used (admin, guide, api...).
     */
    public function getName(): string;

    /**
     * Logged in or not.
     */
    public function check(): bool;

    /**
     * Guest (not logged in) or not.
     */
    public function guest(): bool;

    /**
     * The subject is currently logged in, null if not authenticated.
     */
    public function user(): ?Authenticatable;

    /**
     * Get the currently logged in object, throw a 401 error if not authenticated.
     *
     * @throws AuthenticationException
     */
    public function authenticate(): Authenticatable;

    /**
     * Identifier of the currently logged in subject.
     */
    public function id(): mixed;

    /**
     * Check login information without recording the login session.
     */
    public function validate(array $credentials = []): bool;

    /**
     * Is there already a resolved object in guard?
     */
    public function hasUser(): bool;

    /**
     * Directly assign the currently logged in object.
     */
    public function setUser(Authenticatable $user): static;

    /**
     * Guard user data source.
     */
    public function getProvider(): UserProvider;
}
