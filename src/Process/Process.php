<?php

namespace Ryra\Core\Process;

use InvalidArgumentException;
use LogicException;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Runs a program without a shell. For pipes, redirections or variables, call one:
 *
 *   Process::run(['sh', '-c', 'cat log | grep error']);
 */
class Process
{
    private ?int $timeout = 60;
    private ?float $idleTimeout = null;
    private ?string $cwd = null;
    private ?array $env = null;
    private bool $tty = false;
    private bool $pty = false;
    private bool $silent = false;
    private array $options = [];
    private ?SymfonyProcess $process = null;

    public function path(string $cwd): static
    {
        $this->cwd = $cwd;
        return $this;
    }

    public function timeout(int $timeout): static
    {
        $this->timeout = $timeout;
        return $this;
    }

    public function idleTimeout(int $idleTimeout): static
    {
        $this->idleTimeout = $idleTimeout;
        return $this;
    }

    public function forever(): static
    {
        $this->timeout = null;
        return $this;
    }

    public function env(array $env): static
    {
        $this->env = $env;
        return $this;
    }

    public function tty(): static
    {
        $this->tty = true;
        return $this;
    }

    public function pty(): static
    {
        $this->pty = true;
        return $this;
    }

    public function quietly(): static
    {
        $this->silent = true;
        return $this;
    }

    /**
     * Run the command and wait for its end.
     *
     * @param string|list<string> $command In an array every item is one argument, whatever it contains:
     *                                     use it for values that come from outside.
     */
    public function run(string|array $command): ProcessResult
    {
        $this->process = $this->buildSymfonyProcess($command);
        $this->process->run();
        return new ProcessResult($this->process);
    }

    /**
     * Start the command without waiting. Keep the returned object: PHP stops the process
     * when the object is destroyed.
     *
     * @param string|list<string> $command
     */
    public function start(string|array $command): static
    {
        $this->process = $this->buildSymfonyProcess($command);
        $this->process->start();
        return $this;
    }

    public function options(array $options = []): static
    {
        $this->options = $options;
        return $this;
    }

    public function id(): ?int
    {
        return $this->process?->getPid();
    }

    public function wait(): ProcessResult
    {
        $this->started()->wait();
        return new ProcessResult($this->process);
    }

    public function running(): bool
    {
        return $this->process?->isRunning() ?? false;
    }

    public function latestOutput(): string
    {
        return $this->started()->getIncrementalOutput();
    }

    public function latestErrorOutput(): string
    {
        return $this->started()->getIncrementalErrorOutput();
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        return $this->process?->stop($timeout, $signal);
    }

    protected function started(): SymfonyProcess
    {
        return $this->process ?? throw new LogicException('The process has not been started. Call start() first.');
    }

    protected function buildSymfonyProcess(string|array $command): SymfonyProcess
    {
        $arguments = is_array($command) ? array_values($command) : CommandLine::parse($command);

        if (($arguments[0] ?? '') === '') {
            throw new InvalidArgumentException('The command is empty.');
        }

        $process = new SymfonyProcess(
            $arguments,
            $this->cwd,
            $this->env,
            timeout: $this->timeout
        );

        if ($this->options) {
            $process->setOptions($this->options);
        }

        $process->setTty($this->tty);
        $process->setPty($this->pty);
        if ($this->idleTimeout) {
            $process->setIdleTimeout($this->idleTimeout);
        }

        if ($this->silent) {
            $process->disableOutput();
        }

        return $process;
    }
}