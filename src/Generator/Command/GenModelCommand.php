<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Generator\GeneratorCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;

#[AsCommand(name: 'gen:model', description: 'Generate a new Model file')]
class GenModelCommand extends GeneratorCommand
{
    #[Argument('Model name, e.g. User, agent-tour')]
    private string $name = '';

    #[Option('The module the model belongs to')]
    private string $module = '';
    
    #[Option('Overwrite the file if it already exists', 'f')]
    private bool $force = false;

    protected function stubName(): string
    {
        return 'model';
    }

    protected function subFolder(): string
    {
        return 'Models';
    }

    protected function fileSuffix(): string
    {
        return '';
    }

    protected function stripSuffix(string $name): string
    {
        return preg_match('/model$/i', $name, $m, PREG_OFFSET_CAPTURE)
            ? substr($name, 0, $m[0][1])
            : $name;
    }

    protected function extraReplacements(string $baseName, string $moduleClass, string $module): array
    {
        return ['table' => $this->toPlural(strtolower($baseName))];
    }

    public function handle(): void
    {
        $this->generate($this->name, $this->module, $this->force);
    }
}
