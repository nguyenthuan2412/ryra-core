<?php

namespace Ryra\Core\Http\Middleware;

use Throwable;
use Ryra\Core\App;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\Session\Middleware\StartSession;

class HandleException
{
    public function __construct(protected App $app) {}

    public function handle(Request $request, \Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (\Throwable $th) {
            $response = $this->app->get('http.handle_exception')
                ->render($request, $th);

            if ($request->hasSession()) {
                // The exception skipped the end of StartSession: without this, the errors, the old input
                // and the flash data set while rendering would be lost.
                $response = StartSession::finish($request, $response);
            }
        }

        return $response;
    }
}