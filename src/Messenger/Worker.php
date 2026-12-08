<?php

namespace Ryra\Core\Messenger;

use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Log\Log;
use Ryra\Core\Messenger\Handler\MessageHandlerResolverInterface;
use Ryra\Core\Messenger\Transport\ConsumableTransportInterface;
use Ryra\Core\Messenger\Transport\TransportInterface;
use Swoole\Coroutine as SwooleCo;
use Swoole\Coroutine\Channel;

/**
 * Get messages from the queue and run the corresponding handler.
 *
 *  - Transport identity push (AMQP): broker sends, maximum $concurrency messages run in PARALLEL (one message per
 *    coroutine); When finished, ack, if there are errors, reject (don't repeat the failed message indefinitely - the handler takes care of the retry).
 *  - Other transport (database): asked periodically, one message at a time.
 *  - Lost connection: wait then reconnect (1s, 2s, 5s, 10s...). The unacknowledged message is delivered by the broker.
 *  - SIGTERM / SIGINT: stop receiving new messages, wait for running messages to finish (up to $drainSeconds) and then exit.
 *
 * Running outside of coroutine (CLI command) automatically opens the coroutine environment with full hooks (DB pool, HTTP client...).
 */
class Worker
{
    protected bool $stopping = false;

    protected int $inFlight = 0;

    /** External stop condition (e.g. Process Pool child process: pool is stopped). */
    protected ?\Closure $stopWhen = null;

    public function __construct(
        private TransportInterface $transport,
        private MessageHandlerResolverInterface $handlerResolver,
        private int $concurrency = 1,
        private array $queues = [],
        private int $drainSeconds = 300,
    ) {}

    public function run(): void
    {
        if (SwooleCo::getCid() > 0) {
            $this->loop();

            return;
        }
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        \Swoole\Coroutine\run(fn () => $this->loop());
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * Run in a process managed by a signal elsewhere (Process Pool holds SIGTERM): stop when $condition() = true,
     * Workers do not register SIGTERM / SIGINT themselves.
     */
    public function stopWhen(callable $condition): static
    {
        $this->stopWhen = $condition(...);

        return $this;
    }

    protected function stopped(): bool
    {
        if (!$this->stopping && $this->stopWhen !== null && ($this->stopWhen)()) {
            $this->stopping = true;
        }

        return $this->stopping;
    }

    protected function loop(): void
    {
        $signals = $this->stopWhen === null;
        foreach ($signals ? [SIGTERM, SIGINT] : [] as $signal) {
            \Swoole\Process::signal($signal, function () {
                Log::info('[messenger] Receive stop signal: wait for running messages to finish then exit.');
                $this->stopping = true;
            });
        }

        $backoff = [1, 2, 5, 10, 30];
        $fails = 0;
        while (!$this->stopped()) {
            try {
                $this->transport instanceof ConsumableTransportInterface ? $this->consume($this->transport) : $this->poll();
                $fails = 0;
            } catch (\Throwable $e) {
                $wait = $backoff[min($fails++, count($backoff) - 1)];
                Log::warning('[messenger] Queue connection error, try again later ' . $wait . 's: ' . $e->getMessage());
                if ($this->transport instanceof ConsumableTransportInterface) {
                    $this->transport->close();
                }
                SwooleCo::sleep($wait);
            }
        }

        foreach ($signals ? [SIGTERM, SIGINT] : [] as $signal) {
            \Swoole\Process::signal($signal, null);
        }
    }

    protected function consume(ConsumableTransportInterface $transport): void
    {
        // Coroutine finishes processing and pushes the result here; main ring (holding AMQP channel) ack/reject - a single coroutine
        // Write to the socket, do not overlap.
        $done = new Channel(max(64, $this->concurrency * 4));
        $settle = function () use ($transport, $done) {
            while (($item = $done->pop(0.001)) !== false) {
                [$envelope, $ok] = $item;
                $this->inFlight--;
                try {
                    $ok ? $transport->ack($envelope) : $transport->reject($envelope);
                } catch (\Throwable $e) {
                    // Channel closed: broker will redeliver message (processed at least once).
                    Log::warning('[messenger] Unable to ack message (will be redelivered): ' . $e->getMessage());
                }
            }
        };

        $deadline = null;
        $transport->consume(
            $this->queues,
            function (Envelope $envelope) use ($done, $transport) {
                if ($this->stopped()) {
                    $transport->requeue($envelope); // stopping: return to another worker / next run

                    return;
                }
                $this->inFlight++;
                Coroutine::create(function () use ($envelope, $done) {
                    $done->push([$envelope, $this->handle($envelope)]);
                });
            },
            $settle,
            function () use (&$deadline) {
                if (!$this->stopped()) {
                    return false;
                }
                $deadline ??= time() + $this->drainSeconds;

                return $this->inFlight <= 0 || time() >= $deadline;
            },
            $this->concurrency,
        );
        $settle();
        $transport->close();
    }

    protected function poll(): void
    {
        while (!$this->stopped()) {
            $envelope = $this->transport->get($this->queues);
            if ($envelope === null) {
                SwooleCo::sleep(1);
                continue;
            }
            $this->handle($envelope) ? $this->transport->ack($envelope) : $this->transport->reject($envelope);
        }
    }

    /** Run the message handler. true = success. */
    protected function handle(Envelope $envelope): bool
    {
        $body = $envelope->getBody();
        $handler = $this->handlerResolver->resolve($body);
        if ($handler === null) {
            Log::error('[messenger] There is no handler for message ' . get_class($body));

            return false;
        }
        try {
            $handler($body);

            return true;
        } catch (\Throwable $e) {
            Log::error('[messenger] Handler ' . get_class($body) . ' error:' . $e->getMessage(), ['exception' => $e]);

            return false;
        }
    }
}
