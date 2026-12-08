<?php

namespace Ryra\Core\Auth\Drivers;

use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Exception\AuthenticationException;

/**
 * Authenticate using HTTP Basic (header "Authorization: Basic base64(user:pass)").
 */
class BasicDriver extends AbstractDriver
{
    protected function resolveUser(): ?Authenticatable
    {
        $credentials = $this->credentialsFromRequest();

        if (\is_null($credentials)) {
            return null;
        }

        return $this->retrieveByCredentials($credentials);
    }

    /**
     * Returns error 401 with challenge so the browser displays a login dialog box.
     */
    public function authenticate(): Authenticatable
    {
        if ($user = $this->user()) {
            return $user;
        }

        throw new AuthenticationException(
            guard: $this->name,
            headers: ['WWW-Authenticate' => \sprintf('Basic realm="%s"', $this->config('realm', 'Restricted'))],
        );
    }

    /**
     * Separate account and password from Authorization header.
     */
    protected function credentialsFromRequest(): ?array
    {
        $header = (string) $this->request()->header('Authorization', '');

        if (!\str_starts_with(\strtolower($header), 'basic ')) {
            return null;
        }

        $decoded = \base64_decode(\substr($header, 6), true);

        if ($decoded === false || !\str_contains($decoded, ':')) {
            return null;
        }

        [$username, $password] = \explode(':', $decoded, 2);

        if ($username === '' || $password === '') {
            return null;
        }

        return [
            $this->config('username_field', 'email') => $username,
            'password' => $password,
        ];
    }
}
