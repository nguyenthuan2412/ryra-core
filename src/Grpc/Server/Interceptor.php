<?php

namespace Ryra\Core\Grpc\Server;

use Closure;

/**
 * Interceptor (middleware) cho gRPC server.
 *
 * $request is message (unary / server streaming) or iterable messages (client streaming).
 * Call $next($request, $context) to continue running, the return value is response (or iterable when the server is streaming).
 */
interface Interceptor
{
    public function intercept(mixed $request, ServerContext $context, Closure $next): mixed;
}
