<?php

namespace Ryra\Core\Auth\Drivers;

use Ryra\Core\App;
use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Contracts\StatefulGuard;
use Ryra\Core\Session\Session;

/**
 * Session-based authentication (for web interface).
 */
class SessionDriver extends AbstractDriver implements StatefulGuard
{
    /**
     * Log only for the current request, not the session.
     */
    protected bool $once = false;

    protected function resolveUser(): ?Authenticatable
    {
        $id = $this->session()?->get($this->sessionKey());

        return \is_null($id) ? null : $this->provider->retrieveById($id);
    }

    public function attempt(array $credentials = []): bool
    {
        $user = $this->retrieveByCredentials($credentials);

        if (\is_null($user)) {
            return false;
        }

        $this->login($user);

        return true;
    }

    public function once(array $credentials = []): bool
    {
        $user = $this->retrieveByCredentials($credentials);

        if (\is_null($user)) {
            return false;
        }

        $this->once = true;
        $this->setUser($user);

        return true;
    }

    public function login(Authenticatable $user): void
    {
        if ($session = $this->session()) {
            // An id known before login (session fixation) must not give access to the account.
            $session->regenerate();
            $session->put($this->sessionKey(), $user->getAuthIdentifier());
        }
        $this->setUser($user);
    }

    public function loginUsingId(mixed $id): ?Authenticatable
    {
        $user = $this->provider->retrieveById($id);

        if (\is_null($user)) {
            return null;
        }

        $this->login($user);

        return $user;
    }

    public function logout(): void
    {
        if ($session = $this->session()) {
            $session->forget($this->sessionKey());
            // Also refuses a request that is saving the old login at the same time.
            $session->regenerate();
        }

        $this->once = false;
        $this->forgetUser();
    }

    /**
     * Are you in single sign-on mode (no session saved).
     */
    public function isOnce(): bool
    {
        return $this->once;
    }

    /**
     * The key stores the user's identity within the session, separately for each guard.
     */
    public function sessionKey(): string
    {
        return $this->config('session_key')
            ?? 'login_' . $this->name . '_' . \sha1(static::class);
    }

    /**
     * Session of the current request, null if StartSession middleware is not enabled.
     */
    protected function session(): ?Session
    {
        if (!App::hasService('session')) {
            return null;
        }

        return App::service('session');
    }
}
