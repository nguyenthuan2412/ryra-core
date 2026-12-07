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
    description: 'Sinh DTO #[Message], enum và interface #[Service] từ file .proto (vd .proto của service khác)'
)]
class DtoCommand extends Command
{
    #[Argument('File .proto (các file import sẽ được sinh kèm)')]
    private array $files;

    #[Option('Module chứa class sinh ra, vd Billing => Ryra\Modules\Billing\Grpc', 'm')]
    private string $module = '';
    
    #[Option('Namespace gốc (thay cho --module)')]
    private string $namespace = '';
    
    #[Option('Thư mục ghi file (thay cho --module)')]
    private string $path = '';
    
    #[Option('Thư mục tìm file import', 'I')]
    private array $include = [];
    
    #[Option('Chỉ in ra màn hình, không ghi file')]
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
            $this->error('Cần --module=<Tên module>, hoặc cả --namespace và --path.');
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
