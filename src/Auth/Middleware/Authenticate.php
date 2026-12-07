<?php

namespace Ryra\Core\Auth\Middleware;

use Ryra\Core\App;
use Ryra\Core\Auth\AuthManager;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

/**
 * Chặn request chưa đăng nhập.
 *
 * Do middleware được khai báo bằng tên class nên mỗi guard tạo một lớp con:
 *
 *     class AuthAdmin extends Authenticate
 *     {
 *         protected ?string $guard = 'admin';
 *     }
 *
 * RouteDispatcher dùng lại một instance middleware cho mọi request của worker, nên
 * AuthManager (scoped theo request) phải lấy lại ở mỗi lần handle(), không giữ trong property.
 */
class Authenticate
{
    /**
     * Guard được sử dụng, null là guard mặc định trong config.
     */
    protected ?string $guard = null;

    public function handle(Request $request, callable $next): Response
    {
        /** @var AuthManager $auth */
        $auth = App::service('auth');
        $auth->guard($this->guard)->authenticate();

        // Các đoạn code phía sau chỉ cần gọi auth() là ra đúng guard này.
        $auth->shouldUse($this->guard);

        return $next($request);
    }
}
