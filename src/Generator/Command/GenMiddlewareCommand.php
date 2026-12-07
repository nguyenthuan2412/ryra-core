<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Generator\GeneratorCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;

#[AsCommand(
    name: 'gen:middleware',
    description: 'Generate a new Middleware file'
)]
class GenMiddlewareCommand extends GeneratorCommand
{
    #[Argument('Middleware name, e.g. Auth, RateLimit')]
    private string $name = '';

    #[Option('The module the middleware belongs to')]
    private string $module = '';

    #[Option('Overwrite the file if it already exists', 'f')]
    private bool $force = false;

    protected function stubName(): string
    {
        return 'middleware';
    }

    protected function subFolder(): string
    {
        return 'Middlewares';
    }

    protected function fileSuffix(): string
    {
        return 'Middleware';
    }

    protected function stripSuffix(string $name): string
    {
        return preg_match('/middleware$/i', $name, $m, PREG_OFFSET_CAPTURE)
            ? substr($name, 0, $m[0][1])
            : $name;
    }

    public function handle(): void
    {
        $this->generate($this->name, $this->module, $this->force);
    }
}
