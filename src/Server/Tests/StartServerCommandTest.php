<?php

namespace Ryra\Core\Server\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Process\ProcessServiceProvider;
use Ryra\Core\Server\Command\StartServerCommand;

class StartServerCommandTest extends TestCase
{
    private ?App $previousApp;
    private string $previousFolder;
    private string $folder;

    protected function setUp(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);

        $this->previousFolder = getcwd();
        $this->folder = sys_get_temp_dir() . '/ryra-serve-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/vendor/bin', 0777, true);
        // Writes more than a pipe can hold, then says where it runs and waits.
        file_put_contents($this->folder . '/vendor/bin/ryra-watcher', <<<'PHP'
            <?php
            echo str_repeat('x', 300000);
            file_put_contents('started.tmp', getmypid() . ' ' . posix_getppid());
            rename('started.tmp', 'started');
            sleep(20);
            PHP);

        $app = App::getInstance();
        (new \ReflectionProperty($app, 'basePath'))->setValue($app, $this->folder);
        $config = new Repository();
        $config->set('app', ['swoole' => [
            'default' => 'fake',
            'server' => ['fake' => ['driver' => FakeServer::class, 'port' => 1]],
        ]]);
        $app->singleton('config', static fn() => $config);
        (new ProcessServiceProvider($app))->register();
        FakeServer::$started = null;
        FakeServer::$whileRunning = null;
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
        chdir($this->previousFolder);
        @unlink($this->folder . '/started');
        unlink($this->folder . '/vendor/bin/ryra-watcher');
        rmdir($this->folder . '/vendor/bin');
        rmdir($this->folder . '/vendor');
        rmdir($this->folder);
    }

    private function command(bool $watch): StartServerCommand
    {
        $command = new StartServerCommand();
        (new \ReflectionProperty($command, 'app'))->setValue($command, App::getInstance());
        (new \ReflectionProperty($command, 'watch'))->setValue($command, $watch);

        return $command;
    }

    public function test_it_starts_the_configured_server(): void
    {
        FakeServer::$whileRunning = fn() => $this->assertFileDoesNotExist($this->folder . '/started');
        $this->command(false)->handle();
        $this->assertSame([App::getInstance(), ['driver' => FakeServer::class, 'port' => 1]], FakeServer::$started);
        $this->assertInstanceOf(FakeServer::class, App::getInstance()->get('server'));
    }

    public function test_the_watcher_lives_as_long_as_the_server(): void
    {
        FakeServer::$whileRunning = function () {
            for ($i = 0; $i < 400 && !is_file($this->folder . '/started'); $i++) {
                usleep(10_000);
            }

            $this->assertFileExists($this->folder . '/started', 'The watcher did not start, or it waits on its output.');
            [$pid, $parent] = explode(' ', file_get_contents($this->folder . '/started'));
            $this->assertSame(getmypid(), (int) $parent, 'The watcher sends the reload signal to its parent.');

            gc_collect_cycles();
            usleep(50_000);
            $this->assertTrue(posix_kill((int) $pid, 0), 'PHP stopped the watcher.');
        };

        $this->command(true)->handle();
        $this->assertNotNull(FakeServer::$started);
    }
}
