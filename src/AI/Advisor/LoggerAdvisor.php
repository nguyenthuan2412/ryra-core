<?php

namespace Ryra\Core\AI\Advisor;

use Closure;
use Psr\Log\LoggerInterface;
use Ryra\Core\AI\Response\ChatResponse;
use Throwable;

/**
 * Record each model call: which model, how long it takes, how many tokens it costs.
 *
 * Without this data, it is impossible to know how much AI features are costing
 * and where is it slow?
 */
class LoggerAdvisor extends BaseAdvisor
{
    public function __construct(
        protected LoggerInterface $logger,
        protected string $level = 'info',
        /** Include prompt content - consider it because it may contain personal data. */
        protected bool $logContent = false,
    ) {
        // Located on the outside to measure the time of other advisors.
        $this->order = 0;
    }

    public function advise(ChatRequest $request, Closure $next): ChatResponse
    {
        $startedAt = microtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->logger->error('AI call failed', [
                'model' => $request->options->getModel(),
                'duration_ms' => $this->elapsed($startedAt),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $this->logger->log($this->level, 'AI call completed', array_filter([
            'provider' => $response->provider,
            'model' => $response->model,
            'duration_ms' => $this->elapsed($startedAt),
            'finish_reason' => $response->finishReason->value,
            'tool_calls' => count($response->toolCalls) ?: null,
            'usage' => $response->usage->toArray(),
            'messages' => $this->logContent ? $request->prompt->toArray() : null,
            'response' => $this->logContent ? $response->text : null,
        ], static fn (mixed $value): bool => $value !== null));

        return $response;
    }

    protected function elapsed(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
