<?php

namespace Ryra\Core\Http\Middleware;

use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

/**
 * Header bảo mật áp dụng cho mọi response.
 * HSTS chỉ có hiệu lực khi trang được phục vụ qua HTTPS (Cloudflare luôn bật HTTPS cho pinxa.cloud).
 */
class SecurityHeaders
{
    public function handle(Request $request, \Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // 1 năm. Chưa bật preload/includeSubDomains cho đến khi toàn bộ subdomain chắc chắn HTTPS.
        $response->withHeader('Strict-Transport-Security', 'max-age=31536000');

        return $response;
    }
}
