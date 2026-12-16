<?php

declare(strict_types=1);

namespace Ryra\Core\Messenger\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Messenger\Command\ConsumeMessagesCommand;

/**
 * Runs messenger:consume for real in a child process (see Fixtures/consume.php):
 * a Swoole Process\Pool cannot be started from inside a coroutine, and it must
 * not be forked from the PHPUnit process either.
 */
class ConsumeMessagesCommandTest extends TestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/consume.php';

    public function test_command_does_not_wrap_handle_in_a_coroutine(): void
    {
        $this->assertFalse((new ConsumeMessagesCommand())->runInCoroutine);
    }

    public function test_single_worker_consumes_inside_a_coroutine(): void
    {
        [$output, $exitCode] = $this->runConsume(workers: 1);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringNotContainsString('deadlock', $output);
        $this->assertSame(1, preg_match_all('/^ready pid=\d+ cid=(\d+)$/m', $output, $m), $output);
        $this->assertGreaterThan(0, (int) $m[1][0], 'transport must be created inside a coroutine');
    }

    public function test_multiple_workers_start_a_process_pool(): void
    {
        [$output, $exitCode] = $this->runConsume(workers: 3);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringNotContainsString('deadlock', $output);

        preg_match_all('/^ready pid=(\d+) cid=(\d+)$/m', $output, $m);
        $this->assertCount(3, $m[1], $output);
        $this->assertCount(3, array_unique($m[1]), 'each worker must run in its own process');

        foreach ($m[2] as $cid) {
            $this->assertGreaterThan(0, (int) $cid, 'pool workers must run inside a coroutine');
        }
    }

    /**
     * Start the command, wait until every worker is ready, then SIGTERM it.
     *
     * @return array{0: string, 1: int}
     */
    private function runConsume(int $workers): array
    {
        $process = proc_open(
            [PHP_BINARY, self::FIXTURE, (string) $workers],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        $this->assertIsResource($process);
        stream_set_blocking($pipes[1], false);

        $output = '';
        $deadline = microtime(true) + 15;

        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            $output .= (string) stream_get_contents($pipes[1]);

            if (substr_count($output, 'ready pid=') >= $workers) {
                break;
            }

            usleep(50_000);
        }

        $status = proc_get_status($process);

        if ($status['running']) {
            usleep(300_000); // let workers settle into their loop before stopping
            proc_terminate($process, SIGTERM);

            while (microtime(true) < $deadline && ($status = proc_get_status($process))['running']) {
                $output .= (string) stream_get_contents($pipes[1]);
                usleep(50_000);
            }

            if ($status['running']) {
                proc_terminate($process, SIGKILL);
                $output .= "\n[test] process did not stop after SIGTERM";
            }
        }

        $output .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $closeCode = proc_close($process);

        // proc_get_status() reports the real exit code only once.
        $exitCode = $status['running'] ? -1 : ($status['exitcode'] !== -1 ? $status['exitcode'] : $closeCode);

        if ($status['signaled'] ?? false) {
            $exitCode = 128 + $status['termsig'];
        }

        return [$output, $exitCode];
    }
}
