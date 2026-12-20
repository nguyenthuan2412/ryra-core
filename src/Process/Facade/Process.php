<?php

namespace Ryra\Core\Process\Facade;

use Ryra\Core\Process\ProcessResult;
use Ryra\Core\Support\Facade;

/**
 * Every call starts from a new process builder.
 *
 * @method static \Ryra\Core\Process\Process path(string $cwd)
 * @method static \Ryra\Core\Process\Process timeout(int $timeout)
 * @method static \Ryra\Core\Process\Process idleTimeout(int $idleTimeout)
 * @method static \Ryra\Core\Process\Process forever()
 * @method static \Ryra\Core\Process\Process env(array $env)
 * @method static \Ryra\Core\Process\Process tty()
 * @method static \Ryra\Core\Process\Process pty()
 * @method static \Ryra\Core\Process\Process quietly()
 * @method static \Ryra\Core\Process\Process options(array $options = [])
 * @method static \Ryra\Core\Process\Process start(string|array $command)
 * @method static ProcessResult run(string|array $command)
 *
 * @see \Ryra\Core\Process\Process
 */
class Process extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'process';
    }
}