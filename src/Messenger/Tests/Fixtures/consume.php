<?php

declare(strict_types=1);

/**
 * Runs `messenger:consume` for real in a separate process (a Swoole
 * Process\Pool must not be forked from the PHPUnit process).
 *
 * Usage: php consume.php <workers>
 *
 * Prints "ready pid=<pid> cid=<cid>" once per worker when its transport is
 * created, then idles until SIGTERM.
 */

require __DIR__.'/../../../../vendor/autoload.php';

use Psr\Log\NullLogger;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Messenger\Command\ConsumeMessagesCommand;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Handler\MessageHandlerResolverInterface;
use Ryra\Core\Messenger\Transport\TransportFactory;
use Ryra\Core\Messenger\Transport\TransportInterface;
use Swoole\Coroutine;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;

$workers = (int) ($argv[1] ?? 1);

App::getInstance()->singleton('log', static fn () => new class {
    public function get(): NullLogger
    {
        return new NullLogger();
    }
});

$config = new class extends Repository {
    public function get(string $name, mixed $default = null): mixed
    {
        return match ($name) {
            'messenger.default' => 'fake',
            'messenger.connections.fake' => ['driver' => 'fake', 'queue' => 'default'],
            default => $default,
        };
    }
};

$transport = new class implements TransportInterface {
    public function send(Envelope $envelope): Envelope
    {
        return $envelope;
    }

    public function get(array $queues = []): ?Envelope
    {
        return null;
    }

    public function ack(Envelope $envelope): void
    {
    }

    public function reject(Envelope $envelope): void
    {
    }
};

$factory = new class($transport) extends TransportFactory {
    public function __construct(private TransportInterface $fake)
    {
    }

    public function createTransport(string $connection): TransportInterface
    {
        fwrite(STDOUT, 'ready pid='.getmypid().' cid='.Coroutine::getCid().PHP_EOL);
        fflush(STDOUT);

        return $this->fake;
    }
};

$resolver = new class implements MessageHandlerResolverInterface {
    public function addHandler(string $message, string $messageHandler): void
    {
    }

    public function resolve(object $message): ?callable
    {
        return null;
    }

    public function hasHandler(string|object $message): bool
    {
        return false;
    }
};

$command = new ConsumeMessagesCommand();
$ref = new ReflectionObject($command);
foreach (['config' => $config, 'transportFactory' => $factory, 'handlerResolver' => $resolver] as $prop => $value) {
    $ref->getProperty($prop)->setValue($command, $value);
}

exit($command->run(new ArrayInput(['--workers' => (string) $workers]), new StreamOutput(STDOUT)));
