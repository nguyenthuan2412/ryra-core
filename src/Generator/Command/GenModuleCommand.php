<?php

namespace Ryra\Core\Generator\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;
use Ryra\Core\App;

#[AsCommand(name: 'gen:module', description: 'Scaffold a new module')]
class GenModuleCommand extends Command
{
    #[Argument('Module name, e.g. tour, booking, new_feature')]
    private string $name = '';

    #[Option('Display name shown in module config')]
    private string $display = '';

    #[Option('Overwrite if module already exists', 'f')]
    private bool $force = false;

    public function handle(): void
    {
        $this->title('Gen Module');

        if (empty($name)) {
            $this->error('Name is required. Usage: php vietiso gen:module <name>');
            return;
        }

        $moduleKey   = strtolower($name);
        $displayName = $display ?: $moduleKey;
        $root        = join_paths(App::root(), 'modules', $moduleKey);
        $moduleFile  = join_paths($root, "$moduleKey.module.php");

        if (file_exists($moduleFile) && !$force) {
            $this->error(["Module \"$moduleKey\" already exists.", 'Use --force to overwrite.']);
            return;
        }

        if (!is_dir($root)) {
            mkdir($root, 0755, true);
        }

        file_put_contents($moduleFile, $this->applyReplacements($this->loadStub('module'), [
            'displayName' => $displayName,
        ]));

        $this->success("Created: $moduleFile");
    }

    private function loadStub(string $name): string
    {
        $fileName = join_paths(__DIR__, '..', 'Stubs', "$name.stub");
        return file_get_contents($fileName);
    }

    private function applyReplacements(string $stub, array $replacements): string
    {
        foreach ($replacements as $key => $value) {
            $stub = str_replace("{{$key}}", $value, $stub);
        }
        return $stub;
    }

}
