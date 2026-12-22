<?php

namespace Ryra\Core\Server;

use Ryra\Core\ErrorHandler\ErrorRenderer\CliErrorRenderer;
use Ryra\Core\Server\Attributes\Event;
use Swoole\Server as SwooleServer;
use Swoole\Server\Task;
use Ryra\Core\App;
use Symfony\Component\Console\Output\ConsoleOutput;
use ReflectionClass;


abstract class AbstractServer
{
    protected SwooleServer $swooleServer;

    /**
     * Workers that have started, counted across their processes.
     */
    protected \Swoole\Atomic $startedWorkers;

    public function __construct(protected App $app, array $configs)
    {
        $this->swooleServer = $this->createServer($configs);
        $this->startedWorkers = new \Swoole\Atomic(0);

        $reflectionClass = new ReflectionClass($this);
        $methods = $reflectionClass->getMethods();
        foreach ($methods as $method) {
            $eventAttribute = $method->getAttributes(Event::class);
            if (!empty($eventAttribute)) {
                $event = $eventAttribute[0]->newInstance();
                $this->swooleServer->on((string) $event, [$this, $method->getName()]);
            }
        }
    }

    abstract protected function createServer(array $configs): SwooleServer;

    public function start(): bool
    {
        // Before the workers are made, so it comes above their lines. The port is already open: new Server() binds it.
        $url = App::baseUrl();
        (new ConsoleOutput())->writeln("<fg=green>🚀 Start running on [$url]</>");

        return $this->swooleServer->start();
    }

    public function task(string $task, mixed $data, int $taskWorkerIndex = -1): int|false
    {
        $this->ensureTaskable($task);
        return $this->swooleServer->task([$task, $data], $taskWorkerIndex);
    }

    public function taskWait(string $task, mixed $data, float $timeout = 0.5, int $taskWorkerIndex = -1): int|false
    {
        $this->ensureTaskable($task);
        return $this->swooleServer->taskwait([$task, $data], $timeout, $taskWorkerIndex);
    }

    public function taskWaitMulti(array $tasks, float $timeout = 0.5): bool|array
    {
        foreach ($tasks as $task) {
            $this->ensureTaskable($task);
        }
        return $this->swooleServer->taskWaitMulti($tasks, $timeout);
    }

    public function taskCoroutine(array $tasks, float $timeout = 0.5): bool|array
    {
        return $this->swooleServer->taskCo($tasks, $timeout);
    }

    public function workerId(): int
    {
        return $this->swooleServer->worker_id;
    }

    #[Event('WorkerStart')]
    public function onWorkerStart(SwooleServer $server, int $workerId): void
    {
        // Disable coroutine hooks during worker startup. Otherwise, IO is hooked (exec "find" when scanning
        // module, read file...) will cede CPU to the event loop and the worker receives requests when the route table
        // empty -> returns a series of 404s each time the worker (re)starts.
        $hookFlags = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::setHookFlags(0);
        try {
            App::service('module.installer')->install();
            // Build the route table as soon as all routes of all modules have been registered (dispatcher is singleton,
            // If the first request is created, the route table can be closed before the installation is completed).
            $this->app->get('route.dispatcher')->warmUp($this->app->get('route.collection'));
            (new ConsoleOutput())->writeln("<fg=green;options=bold>✅ Worker #{$workerId} has started successfully!</>");
        } catch (\Throwable $th) {
            CliErrorRenderer::render($th);
        } finally {
            \Swoole\Runtime::setHookFlags($hookFlags);
        }

        // The workers start at the same time: the last one prints this, below their lines.
        $workers = $server->setting['worker_num'] + ($server->setting['task_worker_num'] ?? 0);
        if ($this->startedWorkers->add() === $workers) {
            (new ConsoleOutput())->writeln('<fg=yellow;options=bold>Press Ctr+C to stop the server</>');
        }
    }

    #[Event('Task')]
    public function onTask(SwooleServer $server, Task $task): void
    {
        [$task, $data] = $task->data;
        $task = $this->app->make($task);
        $task->process($data);
    }

    #[Event('ManagerStart')]
    public function onManagerStart(): void
    {
    }

    #[Event('AfterReload')]
    public function onAfterReload(): void
    {
        (new ConsoleOutput())->writeln("\nServer has been restarted");
    }

    protected function ensureTaskable(string $task): void
    {
        if (is_a($task, Taskable::class)) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Expected a Taskable, got %s',
                    is_object($task) ? get_class($task) : gettype($task)
                )
            );
        }
    }

    public function __call(string $method, array $args = []): mixed
    {
        return $this->swooleServer->{$method}(...$args);
    }
}