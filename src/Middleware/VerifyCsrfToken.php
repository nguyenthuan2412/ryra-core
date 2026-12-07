<?php

namespace Ryra\Core\Middleware;

use Ryra\Core\Http\Exception\TokenMismatchException;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

/**
 * Chặn request ghi dữ liệu không mang CSRF token của phiên.
 *
 * Nhận token từ header (fetch) hoặc từ form:
 *   X-CSRF-Token / X-XSRF-TOKEN / _token / _csrf
 * So sánh bằng hash_equals (không lộ token qua thời gian so sánh).
 *
 * Token lấy từ Session::token() - ổn định trong cả phiên, nên trang có nhiều form hoặc gọi
 * fetch nhiều lần vẫn dùng đúng một token.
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
            // Phiên chưa có token (hoặc chưa bật session): không thể xác thực.
            return false;
        }

        $given = $request->header('X-CSRF-Token')
            ?? $request->header('X-XSRF-TOKEN')
            ?? $request->input('_token')
            ?? $request->input('_csrf');

        return is_string($given) && $given !== '' && hash_equals($expected, $given);
    }
}
