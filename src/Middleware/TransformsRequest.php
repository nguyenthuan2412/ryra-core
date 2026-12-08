<?php

namespace Ryra\Core\Middleware;

use Ryra\Core\Http\Request;

class TransformsRequest
{
    public function handle(Request $request, \Closure $next): mixed
    {
        // Check first that if the request has no input, you don't have to create a bag (the bag is created lazily).
        if ($request->hasQueryInput()) {
            $query = $request->query;
            foreach ($query as $key => $value) {
                $query->set($key, $this->transform($key, $value));
            }
        }

        if ($request->hasBodyInput()) {
            $body = $request->request;
            foreach ($body as $key => $value) {
                $body->set($key, $this->transform($key, $value));
            }
        }

        return $next($request);
    }

    protected function transform(string $key, mixed $value): mixed
    {
        return $value;
    }
}