<?php

namespace Ryra\Core\Grpc\Command;

use Ryra\Core\Grpc\Proto\DtoGenerator;
use Ryra\Core\Support\Str;
use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Attributes\Argument;
use Ryra\Core\Console\Command;

#[AsCommand(
    name: 'grpc:dto',
    description: 'Generate DTO #[Message], enum and interface #[Service] from .proto file (eg .proto of another service)'
)]
class DtoCommand extends Command
{
    #[Argument('.proto file (imported files will be generated)')]
    private array $files;

    #[Option('The module contains the generated class, for example Billing => Ryra\\Modules\\Billing\\Grpc', 'm')]
    private string $module = '';
    
    #[Option('Original Namespace (instead of --module)')]
    private string $namespace = '';
    
    #[Option('Directory to write files (instead of --module)')]
    private string $path = '';
    
    #[Option('Directory to find the import file', 'I')]
    private array $include = [];
    
    #[Option('Only print to screen, not write to file')]
    private bool $dryRun = false;

    public function handle(): void
    {
        if ($this->module !== '') {
            $module = Str::studly($this->module);
            $namespace = $this->namespace !== '' ? $this->namespace : "Ryra\\Modules\\$module\\Grpc";
            $path = $this->path !== ''
                ? $this->path
                : base_path(join_paths('modules', Str::snake($module), 'src', 'Grpc'));
        }
        if ($this->namespace === '' || $this->path === '') {
            $this->error('Needs --module=<Module name>, or both --namespace and --path.');
            return;
        }

        try {
            $generated = (new DtoGenerator(
                $namespace,
                [
                    ...$this->include,
                    ...(array) config('grpc.dto.include_paths', []),
                    base_path()
                ],
            ))->generate($files);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return;
        }

        if ($this->dryRun) {
            foreach ($generated as $file => $content) {
                $this->section($file);
                $this->line($content);
            }
            return;
        }

        foreach ($generated as $file => $content) {
            $target = \rtrim($path, '/') . '/' . $file;
            if (!\is_dir(\dirname($target))) {
                \mkdir(\dirname($target), 0775, true);
            }
            \file_put_contents($target, $content);
        }

        $this->listing(\array_keys($generated));
        $this->success(\count($generated) . " file(s) generated in $path ($namespace)");
    }
}
