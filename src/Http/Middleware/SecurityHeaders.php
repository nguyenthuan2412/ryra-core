<?php

namespace Ryra\Core\Http\Middleware;

use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

/**
 * The security header applies to all responses.
 * HSTS is only effective when the page is served over HTTPS (Cloudflare always enables HTTPS for pinxa.cloud).
 */
class SecurityHeaders
{
    public function handle(Request $request, \Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // one year. Do not enable preload/includeSubDomains until the entire subdomain is securely HTTPS.
        $response->withHeader('Strict-Transport-Security', 'max-age=31536000');

        return $response;
    }
}
