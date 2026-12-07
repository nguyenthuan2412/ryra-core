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
 * Lấy message từ queue và chạy handler tương ứng.
 *
 *  - Transport nhận dạng đẩy (AMQP): broker gửi tới, tối đa $concurrency message chạy SONG SONG (mỗi message một
 *    coroutine); xong thì ack, lỗi thì reject (không lặp vô hạn message hỏng - handler tự lo việc thử lại).
 *  - Transport khác (database): hỏi định kỳ, từng message một.
 *  - Mất kết nối: đợi rồi kết nối lại (1s, 2s, 5s, 10s...). Message chưa ack được broker giao lại.
 *  - SIGTERM / SIGINT: ngừng nhận message mới, chờ các message đang chạy xong (tối đa $drainSeconds) rồi thoát.
 *
 * Chạy ngoài coroutine (lệnh CLI) thì tự mở môi trường coroutine với hook đầy đủ (DB pool, HTTP client...).
 */
class Worker
{
    protected bool $stopping = false;

    protected int $inFlight = 0;

    /** Điều kiện dừng từ bên ngoài (vd. tiến trình con của Process Pool: pool đang dừng). */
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
     * Chạy trong tiến trình do nơi khác quản lý tín hiệu (Process Pool giữ SIGTERM): dừng khi $condition() = true,
     * Worker không tự đăng ký SIGTERM / SIGINT.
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
                Log::info('[messenger] Nhận tín hiệu dừng: chờ các message đang chạy xong rồi thoát.');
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
                Log::warning('[messenger] Lỗi kết nối queue, thử lại sau ' . $wait . 's: ' . $e->getMessage());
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
        // Coroutine xử lý xong đẩy kết quả vào đây; vòng chính (đang giữ kênh AMQP) ack / reject - một coroutine duy nhất
        // ghi lên socket, không ghi chồng nhau.
        $done = new Channel(max(64, $this->concurrency * 4));
        $settle = function () use ($transport, $done) {
            while (($item = $done->pop(0.001)) !== false) {
                [$envelope, $ok] = $item;
                $this->inFlight--;
                try {
                    $ok ? $transport->ack($envelope) : $transport->reject($envelope);
                } catch (\Throwable $e) {
                    // Kênh đã đóng: broker sẽ giao lại message (xử lý ít nhất một lần).
                    Log::warning('[messenger] Không ack được message (sẽ được giao lại): ' . $e->getMessage());
                }
            }
        };

        $deadline = null;
        $transport->consume(
            $this->queues,
            function (Envelope $envelope) use ($done, $transport) {
                if ($this->stopped()) {
                    $transport->requeue($envelope); // đang dừng: trả lại cho worker khác / lần chạy sau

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

    /** Chạy handler của message. true = thành công. */
    protected function handle(Envelope $envelope): bool
    {
        $body = $envelope->getBody();
        $handler = $this->handlerResolver->resolve($body);
        if ($handler === null) {
            Log::error('[messenger] Không có handler cho message ' . get_class($body));

            return false;
        }
        try {
            $handler($body);

            return true;
        } catch (\Throwable $e) {
            Log::error('[messenger] Handler ' . get_class($body) . ' lỗi: ' . $e->getMessage(), ['exception' => $e]);

            return false;
        }
    }
}
