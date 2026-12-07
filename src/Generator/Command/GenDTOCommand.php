<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Generator\GeneratorCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;

#[AsCommand(name: 'gen:dto', description: 'Generate a new ValidatedDTO file')]
class GenDTOCommand extends GeneratorCommand
{
    #[Argument('DTO name, e.g. StoreUser, SearchOrder')]
    private string $name = '';

    #[Option('The module the DTO belongs to', 'module')]
    private string $module = '';
    
    #[Option('Overwrite the file if it already exists', 'f')]
    private bool $force = false;

    protected function stubName(): string
    {
        return 'dto';
    }

    protected function subFolder(): string
    {
        return 'DTOs';
    }

    protected function fileSuffix(): string
    {
        return 'DTO';
    }

    protected function stripSuffix(string $name): string
    {
        return preg_match('/dto$/i', $name, $m, PREG_OFFSET_CAPTURE)
            ? substr($name, 0, $m[0][1])
            : $name;
    }

    public function handle(): void
    {
        $this->generate($this->name, $this->module, $this->force);
    }
}
