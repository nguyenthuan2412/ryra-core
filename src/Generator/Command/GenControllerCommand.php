<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Generator\GeneratorCommand;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;

#[AsCommand(
    name: 'gen:controller',
    description: 'Generate a new Controller file'
)]
class GenControllerCommand extends GeneratorCommand
{
    #[Argument('Controller name, e.g. User, agent-tour')]
    private string $name = '';

    #[Option('The module the controller belongs to')]
    private string $module = '';

    #[Option('Overwrite the file if it already exists', 'f')]
    private bool $force = false;

    protected function stubName(): string
    {
        return 'controller';
    }

    protected function subFolder(): string
    {
        return 'Controllers';
    }

    protected function fileSuffix(): string
    {
        return 'Controller';
    }

    protected function moduleSection(): string
    {
        return 'controllers';
    }

    protected function stripSuffix(string $name): string
    {
        return preg_match('/c[ao]nt?r[ao]l{1,2}e?r?$/i', $name, $m, PREG_OFFSET_CAPTURE)
            ? substr($name, 0, $m[0][1])
            : $name;
    }

    protected function extraReplacements(string $baseName, string $moduleClass, string $module): array
    {
        return ['prefix' => 'api/' . $this->toPlural(strtolower($baseName))];
    }

    public function handle(): void
    {
        $this->generate($this->name, $this->module, $this->force);
    }
}
