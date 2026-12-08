<?php

namespace Ryra\Core\Contracts\AI;

use Closure;
use Ryra\Core\AI\Advisor\ChatRequest;
use Ryra\Core\AI\Response\ChatResponse;

/**
 * The class wraps around each model call.
 *
 * Advisor can intervene even before sending (edit prompt, insert context, block content
 * content) and after receipt (logging, saving history, measuring), so that relationships
 * The common center does not have to be repeated in each calling place.
 */
interface Advisor
{
    /**
     * Call $next($request) to forward to the next advisor.
     * Not calling $next means completely blocking the request and returning the response yourself.
     *
     * @param Closure(ChatRequest): ChatResponse $next
     */
    public function advise(ChatRequest $request, Closure $next): ChatResponse;

    /**
     * The small number goes first (outermost).
     */
    public function order(): int;
}
