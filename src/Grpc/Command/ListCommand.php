<?php

namespace Ryra\Core\Grpc\Command;

use Ryra\Core\Container\Inject;
use Ryra\Core\Grpc\Server\ServiceRegistry;
use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'grpc:list', description: 'Liệt kê các rpc đã đăng ký')]
class ListCommand extends Command
{
    #[Inject('grpc.registry')]
    protected ServiceRegistry $registry;

    public function handle(): void
    {
        $rows = [];
        foreach ($this->registry->all() as $service) {
            foreach ($service->methods as $method) {
                $type = match (true) {
                    $method->clientStreaming && $method->serverStreaming => 'bidi',
                    $method->clientStreaming => 'client stream',
                    $method->serverStreaming => 'server stream',
                    default => 'unary',
                };
                $rows[] = [$service->path($method), $type, $service->class . '::' . $method->phpMethod];
            }
        }

        $this->table(['Path', 'Type', 'Handler'], $rows);
    }
}
