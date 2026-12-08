<?php

namespace Ryra\Core\AI\Advisor;

use Closure;
use Ryra\Core\AI\Response\ChatResponse;
use Ryra\Core\AI\Response\FinishReason;

/**
 * Pre-block content that is not allowed to be sent to the provider.
 *
 * Advisor does not call $next, which means the request stops here - just to avoid data leakage
 * Just don't waste money on a call that will definitely be rejected.
 */
class SafeGuardAdvisor extends BaseAdvisor
{
    /**
     * @param array<int, string> $forbidden Forbidden keyword, case-insensitive match.
     */
    public function __construct(
        protected array $forbidden,
        protected string $message = 'This request contains content that is not allowed to be processed.',
    ) {
        // Block as early as possible, before even bothering to query the vector store.
        $this->order = 10;
    }

    public function advise(ChatRequest $request, Closure $next): ChatResponse
    {
        $content = mb_strtolower($request->lastUserMessage()?->content ?? '');

        foreach ($this->forbidden as $term) {
            if ($term !== '' && str_contains($content, mb_strtolower($term))) {
                return new ChatResponse(
                    $this->message,
                    finishReason: FinishReason::ContentFilter,
                    provider: 'safeguard',
                );
            }
        }

        return $next($request);
    }
}
