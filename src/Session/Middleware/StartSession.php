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
        if ($this->isPageVisit($request)) {
            $session->setCurrentUrl($request->fullUrl());
        }

        // When this throws, HandleException calls finish() with the error response.
        return static::finish($request, $next($request));
    }

    /**
     * Redirect back must only lead to pages the user can open again.
     */
    protected function isPageVisit(Request $request): bool
    {
        return $request->isMethod('GET') && !$request->ajax() && !$request->wantsJson();
    }

    /**
     * Save the session of the request and send its cookie with the response.
     */
    public static function finish(Request $request, Response $response): Response
    {
        $manager = App::service('session.manager');
        $session = $request->getSession();

        try {
            $session->save();
        } catch (\Throwable $e) {
            \Ryra\Core\Log\Log::error('Session could not be saved: ' . $e->getMessage());

            // The browser keeps its cookie: a new id would point to a session that does not exist.
            return $response;
        }

        try {
            static::collectGarbage($manager);
        } catch (\Throwable $e) {
            \Ryra\Core\Log\Log::error('Old sessions could not be deleted: ' . $e->getMessage());
        }

        if ($session->isDestroyed()) {
            // The browser may already have the new cookie of the request that changed the id.
            return $response;
        }

        $config = $manager->getSessionConfig();
        $response->withCookie(
            $session->getName(),
            $session->getId(),
            static::getCookieExpirationDate($config),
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
    protected static function getCookieExpirationDate(array $config): Date|int
    {
        return $config['expire_on_close'] ? 0 : Date::instance(
            Date::now()->addRealMinutes($config['lifetime'])
        );
    }

    /**
     * Clean expired sessions probabilistically (session.lottery).
     */
    protected static function collectGarbage(SessionManager $manager): void
    {
        [$probability, $total] = config('session.lottery', [2, 100]);
        if (random_int(1, $total) <= $probability) {
            $manager->driver()->getHandler()->gc(config('session.lifetime') * 60);
        }
    }
}
