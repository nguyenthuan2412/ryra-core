<?php

namespace Ryra\Core\Auth\Middleware;

use Ryra\Core\App;
use Ryra\Core\Auth\AuthManager;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

/**
 * Block requests that are not logged in.
 *
 * Because middleware is declared by class name, each guard creates a subclass:
 *
 *     class AuthAdmin extends Authenticate
 *     {
 *         protected ?string $guard = 'admin';
 *     }
 *
 * RouteDispatcher reuses the same middleware instance for every worker request, so
 * AuthManager (scoped according to request) must be retrieved at each handle(), not kept in the property.
 */
class Authenticate
{
    /**
     * Guard is used, null is the default guard in config.
     */
    protected ?string $guard = null;

    public function handle(Request $request, callable $next): Response
    {
        /** @var AuthManager $auth */
        $auth = App::service('auth');
        $auth->guard($this->guard)->authenticate();

        // The following code only needs to call auth() to correctly issue this guard.
        $auth->shouldUse($this->guard);

        return $next($request);
    }
}
