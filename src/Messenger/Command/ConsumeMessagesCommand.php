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
 *  --workers : worker PROCESS number (default 1). Each process has its own connection, receives and runs its own job;
 *                  Dead processes are re-enabled (Swoole Process Pool).
 *  --concurrency : number of ONE worker jobs running at the same time (default 1 = one job per worker).
 *  --connection : connection in config/messenger.php (default messenger.default).
 *  --queue : queue to listen to, repeat to listen to multiple queues (default connection queue).
 */
#[AsCommand(
    name: 'messenger:consume',
    description: 'Retrieve and process messages from the queue'
)]
class ConsumeMessagesCommand extends Command
{
    /**
     * handle() manages coroutines itself: Swoole refuses to create a
     * Process\Pool from inside a coroutine (--workers > 1 would deadlock),
     * so the single-worker branch opens its own coroutine scheduler instead.
     */
    public bool $runInCoroutine = false;

    #[Inject()]
    private Repository $config;

    #[Inject()]
    private TransportFactory $transportFactory;

    #[Inject()]
    private MessageHandlerResolverInterface $handlerResolver;

    #[Option('Number of worker processes')]
    private int $workers = 1;

    #[Option('Connect in config/messenger.php (default messenger.default)')]
    private string $connection = '';

    #[Option('Queue to listen to (repeat to listen to multiple queues)')]
    private array $queue = [];

    #[Option('Number of jobs a worker runs at the same time')]
    private int $concurrency = 1;

    public function handle(): void
    {
        $connection = $this->connection !== '' ? $this->connection : $this->config->get('messenger.default');
        $settings = (array) $this->config->get("messenger.connections.{$connection}", []);
        if ($settings === []) {
            $this->error("There is no \" connection{$connection}\" trong config/messenger.php.");
            return;
        }

        $queues = array_values(array_filter($this->queue)) ?: array_values(array_filter([(string) ($settings['queue'] ?? '')]));
        $workers = max(1, $this->workers);
        $concurrency = max(1, $this->concurrency);

        $this->line("<info>Messenger</info> connects <comment>{$connection}</comment>, queue <comment>"
            . (implode(', ', $queues) ?: 'default') . "</comment>, <comment>{$workers}</comment> worker × <comment>{$concurrency}</comment> job. Ctrl+C to stop.");

        $consume = function (?\Swoole\Process\Pool $pool = null) use ($connection, $queues, $concurrency) {
            $transport = $this->transportFactory->createTransport($connection);
            $worker = new Worker($transport, $this->handlerResolver, $concurrency, $queues);
            if ($pool !== null) {
                $worker->stopWhen(static fn () => !$pool->workerRunning);
            }
            $worker->run();
        };

        if ($workers === 1) {
            \Co\run($consume);
            return;
        }

        $pool = new \Swoole\Process\Pool($workers, SWOOLE_IPC_NONE, 0, true);
        $pool->on('WorkerStart', function (\Swoole\Process\Pool $pool, int $id) use ($consume) {
            \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
            @cli_set_process_title("php ryra messenger:consume worker #$id");
            $this->line("  worker <comment>#{$id}</comment> (pid " . getmypid() . ') ran');
            $consume($pool);
        });
        $pool->start();
    }
}
