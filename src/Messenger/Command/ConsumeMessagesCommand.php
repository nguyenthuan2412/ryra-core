<?php

namespace Ryra\Core\Messenger\Command;

use Ryra\Core\Messenger\Handler\MessageHandlerResolverInterface;
use Ryra\Core\Messenger\Transport\TransportFactory;
use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Contracts\Config\Repository;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Messenger\Worker;
use Ryra\Core\Container\Inject;
use Ryra\Core\Console\Command;

/**
 * php ryra messenger:consume [--workers=4] [--connection=amqp] [--queue=a --queue=b] [--concurrency=1]
 *
 *  --workers     : số TIẾN TRÌNH worker (mặc định 1). Mỗi tiến trình có kết nối riêng, nhận và chạy job của riêng nó;
 *                  tiến trình chết thì được bật lại (Swoole Process Pool).
 *  --concurrency : số job MỘT worker chạy cùng lúc (mặc định 1 = mỗi worker một job).
 *  --connection  : kết nối trong config/messenger.php (mặc định messenger.default).
 *  --queue       : queue cần nghe, lặp lại để nghe nhiều queue (mặc định queue của kết nối).
 */
#[AsCommand(
    name: 'messenger:consume',
    description: 'Lấy và xử lý message từ queue'
)]
class ConsumeMessagesCommand extends Command
{
    #[Inject()]
    private Repository $config;

    #[Inject()]
    private TransportFactory $transportFactory;

    #[Inject()]
    private MessageHandlerResolverInterface $handlerResolver;

    #[Option('Số tiến trình worker')]
    private int $workers = 1;

    #[Option('Kết nối trong config/messenger.php (mặc định messenger.default)')]
    private string $connection = '';

    #[Option('Queue cần nghe (lặp lại để nghe nhiều queue)')]
    private array $queue = [];

    #[Option('Số job một worker chạy cùng lúc')]
    private int $concurrency = 1;

    public function handle(): void
    {
        $connection = $this->connection !== '' ? $this->connection : $this->config->get('messenger.default');
        $settings = (array) $this->config->get("messenger.connections.{$connection}", []);
        if ($settings === []) {
            $this->error("Không có kết nối \"{$connection}\" trong config/messenger.php.");
            return;
        }

        $queues = array_values(array_filter($this->queue)) ?: array_values(array_filter([(string) ($settings['queue'] ?? '')]));
        $workers = max(1, $this->workers);
        $concurrency = max(1, $this->concurrency);

        $this->line("<info>Messenger</info> kết nối <comment>{$connection}</comment>, queue <comment>"
            . (implode(', ', $queues) ?: 'mặc định') . "</comment>, <comment>{$workers}</comment> worker × <comment>{$concurrency}</comment> job. Ctrl+C để dừng.");

        $consume = function (?\Swoole\Process\Pool $pool = null) use ($connection, $queues, $concurrency) {
            $transport = $this->transportFactory->createTransport($connection);
            $worker = new Worker($transport, $this->handlerResolver, $concurrency, $queues);
            if ($pool !== null) {
                $worker->stopWhen(static fn () => !$pool->workerRunning);
            }
            $worker->run();
        };

        if ($workers === 1) {
            $consume();
            return;
        }

        $pool = new \Swoole\Process\Pool($workers, SWOOLE_IPC_NONE, 0, true);
        $pool->on('WorkerStart', function (\Swoole\Process\Pool $pool, int $id) use ($consume) {
            \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
            @cli_set_process_title("php ryra messenger:consume worker #$id");
            $this->line("  worker <comment>#{$id}</comment> (pid " . getmypid() . ') đã chạy');
            $consume($pool);
        });
        $pool->start();
    }
}
