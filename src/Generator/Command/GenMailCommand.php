<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Generator\GeneratorCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;

#[AsCommand(name: 'gen:mail', description: 'Generate a new Mailable file')]
class GenMailCommand extends GeneratorCommand
{
    #[Argument('Mail name, e.g. WelcomeUser, BookingConfirmation')]
    private string $name = '';

    #[Option('The module the mail belongs to')]
    private string $module = '';

    #[Option('Overwrite the file if it already exists', 'f')]
    private bool $force = false;

    protected function stubName(): string
    {
        return 'mail';
    }

    protected function subFolder(): string
    {
        return 'Mails';
    }

    protected function fileSuffix(): string
    {
        return '';
    }

    protected function extraReplacements(string $baseName, string $moduleClass, string $module): array
    {
        return [
            'module_lower' => strtolower($module)
        ];
    }

    public function handle(): void
    {
        $this->generate($this->name, $this->module, $this->force);
    }
}
