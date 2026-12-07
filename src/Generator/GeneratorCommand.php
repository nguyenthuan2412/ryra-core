<?php

namespace Ryra\Core\Generator;

use Ryra\Core\Module\ModuleManager;
use Ryra\Core\Container\Inject;
use Ryra\Core\Console\Command;
use Ryra\Core\App;

abstract class GeneratorCommand extends Command
{
    #[Inject]
    protected ModuleManager $modules;

    abstract protected function stubName(): string;
    abstract protected function subFolder(): string;
    abstract protected function fileSuffix(): string;

    protected function stripSuffix(string $name): string
    {
        return $name;
    }

    protected function extraReplacements(string $_baseName, string $_moduleClass, string $_module): array
    {
        return [];
    }

    protected function moduleSection(): ?string
    {
        return null;
    }

    protected function generate(string $name, string $module, bool $force): void
    {
        $this->title(ucwords(str_replace(':', ' ', $this->getName())));

        if (empty($name)) {
            $this->error("Name is required. Usage: php ryra {$this->getName()} <name> --module=<module>");
            return;
        }

        if (empty($module)) {
            $this->error('Module is required. Use --module=<module> to specify the target module.');
            return;
        }

        if (!$this->modules->has($module)) {
            $this->error("Module \"$module\" does not exist.");
            return;
        }

        $baseName    = $this->toPascalCase($this->stripSuffix($name));
        $moduleClass = $this->toPascalCase($module);
        $namespace   = "Ryra\\Modules\\{$moduleClass}\\" . $this->subFolder();
        $fileName    = $baseName . $this->fileSuffix() . '.php';
        $path        = join_paths(App::root(), 'modules', $module, 'src', $this->subFolder(), $fileName);

        $replacements = array_merge([
            'namespace' => $namespace,
            'name'      => $baseName,
            'module'    => $moduleClass,
        ], $this->extraReplacements($baseName, $moduleClass, $module));

        $this->table(
            ['Option', 'Value'],
            [
                ['Class',   $baseName . $this->fileSuffix()],
                ['Module',  $moduleClass],
                ['Namespace', $namespace],
                ['Output path', $path],
            ]
        );

        $content = $this->applyReplacements($this->loadStub($this->stubName()), $replacements);
        $this->writeFile($path, $content, $force);

        if ($result === Command::SUCCESS && $this->moduleSection() !== null) {
            $moduleFile = join_paths(App::root(), 'modules', $module, $module . '.module.php');
            $fqcn       = "$namespace\\$baseName{$this->fileSuffix()}";
            $editor     = new ModuleFileEditor();
            if ($editor->addEntry($moduleFile, $this->moduleSection(), $fqcn)) {
                $this->success("Registered in " . basename($moduleFile));
            } else {
                $this->warning("Could not auto-register in {$module}.module.php — add manually.");
            }
        }
    }

    protected function loadStub(string $name): string
    {
        $fileName = join_paths(__DIR__, 'Stubs', "$name.stub");
        return file_get_contents($fileName);
    }

    protected function applyReplacements(string $stub, array $replacements): string
    {
        foreach ($replacements as $key => $value) {
            $stub = str_replace("{{$key}}", $value, $stub);
        }
        return $stub;
    }

    protected function writeFile(string $path, string $content, bool $force): void
    {
        if (file_exists($path) && !$force) {
            $this->error([
                "File already exists: $path",
                'Use --force to overwrite.',
            ]);
            return;
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($path, $content);
        $this->success("Created: $path");
    }

    protected function toPascalCase(string $value): string
    {
        $words = array_map(
            static fn($w) => ucfirst(strtolower($w)),
            preg_split('/[-_\s]+/', $value)
        );
        return implode('', $words);
    }

    protected function toPlural(string $value): string
    {
        if (str_ends_with($value, 's')) {
            return $value;
        }
        if (str_ends_with($value, 'y')) {
            return substr($value, 0, -1) . 'ies';
        }
        return $value . 's';
    }
}
