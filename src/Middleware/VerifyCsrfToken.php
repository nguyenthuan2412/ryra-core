<?php

namespace Ryra\Core\Middleware;

use Ryra\Core\Http\Exception\TokenMismatchException;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

/**
 * Block requests to write data that do not carry the session's CSRF token.
 *
 * Get token from header (fetch) or from form:
 *   X-CSRF-Token / X-XSRF-TOKEN / _token / _csrf
 * Compare using hash_equals (no tokens revealed over comparison time).
 *
 * The token comes from Session::token() - stable throughout the session, so the page has many forms or calls
 * fetch multiple times and still use the same token.
 */
class VerifyCsrfToken
{
    public function handle(Request $request, \Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !$this->valid($request)) {
            throw new TokenMismatchException();
        }

        return $next($request);
    }

    protected function valid(Request $request): bool
    {
        $session = $request->getSession();
        $expected = $session?->get('_token');

        if (!is_string($expected) || $expected === '') {
            // Session without token (or session not enabled): cannot be authenticated.
            return false;
        }

        $given = $request->header('X-CSRF-Token')
            ?? $request->header('X-XSRF-TOKEN')
            ?? $request->input('_token')
            ?? $request->input('_csrf');

        return is_string($given) && $given !== '' && hash_equals($expected, $given);
    }
}
