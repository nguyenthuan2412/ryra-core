<?php

namespace Ryra\Core\Session\Middleware;

use Ryra\Core\App;
use Ryra\Core\Date\Date;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Session\SessionManager;

/**
 * Note: RouteDispatcher creates middleware once and then reuses it for every worker request,
 * So do NOT keep SessionManager (service scoped according to request) in the property.
 * If kept, all users on the same worker will share the same session.
 */
class StartSession
{
    public function handle(Request $request, \Closure $next): Response
    {
        /** @var SessionManager $manager */
        $manager = App::service('session.manager');
        $session = $manager->driver();
        $session->start();

        $request->setSession($session);
        $session->setCurrentUrl($request->fullUrl());
        $response = $next($request);

        try {
            $session->save();
            $this->collectGarbage($manager);
        } catch (\Throwable $e) {
            \Ryra\Core\Log\Log::error('Session could not be saved: ' . $e->getMessage());
        }

        $config = $manager->getSessionConfig();
        $response->withCookie(
            $session->getName(),
            $session->getId(),
            $this->getCookieExpirationDate($config),
            $config['path'],
            $config['domain'],
            $config['secure'],
            $config['http_only'] ?? true,
            false,
            $config['same_site'] ?? null,
            $config['partitioned'] ?? false
        );
        return $response;
    }

    /**
     * Get the cookie lifetime in seconds.
     */
    protected function getCookieExpirationDate(array $config): Date|int
    {
        return $config['expire_on_close'] ? 0 : Date::instance(
            Date::now()->addRealMinutes($config['lifetime'])
        );
    }

    /**
     * Clean expired sessions probabilistically (session.lottery).
     */
    protected function collectGarbage(SessionManager $manager): void
    {
        [$probability, $total] = config('session.lottery');
        if (random_int(1, $total) <= $probability) {
            $manager->driver()->getHandler()->gc(config('session.lifetime') * 60);
        }
    }
}
