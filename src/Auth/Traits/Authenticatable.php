<?php

namespace Ryra\Core\Auth\Traits;

/**
 * Default setting of \Ryra\Core\Auth\Contracts\Authenticatable for the model.
 */
trait Authenticatable
{
    /**
     * The column name contains the hashed password.
     */
    protected string $authPasswordName = 'password';

    public function getAuthIdentifierName(): string
    {
        return $this->getKeyName();
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->getKey();
    }

    public function getAuthPasswordName(): string
    {
        return $this->authPasswordName;
    }

    public function getAuthPassword(): ?string
    {
        $password = $this->getAttribute($this->getAuthPasswordName());

        return \is_null($password) ? null : (string) $password;
    }
}
