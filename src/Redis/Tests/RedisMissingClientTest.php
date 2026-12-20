<?php

namespace Ryra\Core\Redis\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Redis\Connectors\PhpRedisConnector;
use Ryra\Core\Redis\Connectors\PredisConnector;
use RuntimeException;

class RedisMissingClientTest extends TestCase
{
    public static function clients(): array
    {
        return [
            'phpredis' => [PhpRedisConnector::class, 'phpredis extension is not installed.'],
            'predis' => [PredisConnector::class, 'Predis library is not installed. Run: composer require predis/predis'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('clients')]
    public function test_the_message_says_what_to_install(string $connector, string $message): void
    {
        // Seen only by the connectors, and only in this process.
        eval('namespace Ryra\Core\Redis\Connectors;
            function extension_loaded(string $name): bool { return false; }
            function class_exists(string $name): bool { return false; }');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new $connector())->connect([]);
    }
}
