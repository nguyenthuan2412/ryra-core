<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Generator\GeneratorCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;

#[AsCommand(
    name: 'gen:provider',
    description: 'Generate a new ServiceProvider file'
)]
class GenProviderCommand extends GeneratorCommand
{
    #[Argument('Provider name, e.g. User, Payment')]
    private string $name = '';
    
    #[Option('The module the provider belongs to')]
    private string $module = '';

    #[Option('Overwrite the file if it already exists', 'f')]
    private bool $force = false;

    protected function stubName(): string
    {
        return 'provider';
    }

    protected function subFolder(): string
    {
        return 'Providers';
    }

    protected function fileSuffix(): string
    {
        return 'ServiceProvider';
    }

    protected function moduleSection(): string
    {
        return 'providers';
    }

    protected function stripSuffix(string $name): string
    {
        return preg_match('/(service)?provider$/i', $name, $m, PREG_OFFSET_CAPTURE)
            ? substr($name, 0, $m[0][1])
            : $name;
    }

    public function handle(): void
    {
        $this->generate($this->name, $this->module, $this->force);
    }
}
