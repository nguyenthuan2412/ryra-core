<?php

namespace Ryra\Core\Grpc\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Grpc\Server\ServiceRegistry;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Grpc\ProtoGenerator;
use Ryra\Core\Container\Inject;
use Ryra\Core\Console\Command;

#[AsCommand(
    name: 'grpc:proto',
    description: 'Export .proto files from #[Service]/#[Message] classes to share with other services'
)]
class ExportProtoCommand extends Command
{
    #[Inject('grpc.registry')]
    private ServiceRegistry $registry;

    #[Option('.proto file export directory', 'output', 'o')]
    private string $path = '';

    #[Option('Only print to screen, not write to file')]
    private bool $dryRun = false;

    public function handle(): void
    {
        $path = $this->path !== ''
            ? $this->path
            : config('grpc.proto.output', base_path('proto'));

        try {
            $files = (new ProtoGenerator(config('grpc.proto.options', [])))
                ->generate(
                    \array_values($this->registry->all(true)),
                    config('grpc.messages', [])
                );
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return;
        }

        if ($files === []) {
            $this->warning('No gRPC service registered. Add classes to `grpc_services` in your *.module.php or config/grpc.php.');
            return;
        }

        if ($this->dryRun) {
            foreach ($files as $name => $content) {
                $this->section($name);
                $this->line($content);
            }
            return;
        }

        if (!\is_dir($path)) {
            \mkdir($path, 0775, true);
        }
        foreach ($files as $name => $content) {
            \file_put_contents(\rtrim($path, '/') . '/' . $name, $content);
        }

        $this->listing(\array_keys($files));
        $this->success('Exported ' . \count($files) . " proto file(s) to $path");
        return;
    }
}
