<?php

namespace Ryra\Core\Server\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Contracts\Container\Container;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Process\Facade\Process;
use Ryra\Core\Process\Process as RunningProcess;
use Ryra\Core\Container\Inject;
use Ryra\Core\Console\Command;
use Ryra\Core\App;

#[AsCommand(
    name: 'serve',
    description: 'Initialize server application'
)]
class StartServerCommand extends Command
{
    #[Inject()]
    protected Container $app;

    #[Option('Monitor file changes and reload the application.', 'W')]
    protected bool $watch = false;

    public bool $runInCoroutine = false;

    /** The watcher is stopped when this object is destroyed, so it must live as long as the server. */
    private ?RunningProcess $watcher = null;

    public function handle(): void
    {
        $driver = config('app.swoole.default');
        $class = config("app.swoole.server.$driver.driver");
        $server = new $class($this->app, config("app.swoole.server.$driver"));
        $this->app->singleton('server', static fn () => $server);

        if ($this->watch) {
            // Nobody reads its output: without quietly() it would block once the pipe is full.
            $this->watcher = Process::path(App::root())
                ->forever()
                ->quietly()
                ->start('php ./vendor/bin/ryra-watcher');
        }

        $this->app->get('server')->start();
    }
}