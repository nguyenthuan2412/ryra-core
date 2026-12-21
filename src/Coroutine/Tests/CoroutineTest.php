<?php

namespace Ryra\Core\Coroutine\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Ryra\Core\App;
use Ryra\Core\Context\Context;
use Ryra\Core\Coroutine\Channel;
use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Coroutine\Exception\BatchException;
use Ryra\Core\Coroutine\Exception\CoroutineDestroyedException;
use Ryra\Core\Coroutine\Exception\RunningInNonCoroutineException;
use Ryra\Core\Coroutine\Exception\RuntimeException;
use Ryra\Core\Coroutine\Exception\TimeoutException;
use Ryra\Core\Coroutine\Timer;
use Ryra\Core\Coroutine\WaitGroup;
use Ryra\Core\ErrorHandler\Exception\DumperException;
use Swoole\Coroutine as SwooleCo;
use Throwable;

final class CoroutineLogSpy
{
    /** @var list<string> */
    public static array $errors = [];
    public static bool $broken = false;

    public function get(): static
    {
        return $this;
    }

    public function error(string|\Stringable $message): void
    {
        if (self::$broken) {
            throw new \RuntimeException('disk full');
        }
        self::$errors[] = $message instanceof Throwable ? $message->getMessage() : (string) $message;
    }
}

final class Scoped
{
}

class CoroutineTest extends TestCase
{
    private ?App $previousApp;

    protected function setUp(): void
    {
        $instance = new ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);
        App::getInstance()->singleton('log', static fn () => new CoroutineLogSpy());
        CoroutineLogSpy::$errors = [];
        CoroutineLogSpy::$broken = false;
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(App::class, 'instance')->setValue(null, $this->previousApp);
    }

    private function co(callable $test): void
    {
        $error = null;
        SwooleCo\run(static function () use ($test, &$error): void {
            try {
                $test();
            } catch (Throwable $error) {
            }
        });

        if ($error !== null) {
            throw $error;
        }
    }

    private function batchError(callable $run): BatchException
    {
        try {
            $run();
        } catch (BatchException $e) {
            return $e;
        }
        $this->fail('A BatchException must be thrown.');
    }

    /* create ---------------------------------------------------------------- */

    public function test_create_runs_now_with_its_arguments_and_gives_its_id(): void
    {
        $this->co(function (): void {
            $seen = [];
            $coroutine = Coroutine::create(function (int $a, int $b) use (&$seen): void {
                $seen = [$a, $b, Coroutine::id(), Coroutine::pid()];
                SwooleCo::sleep(0.01);
            }, 1, 2);

            $this->assertSame([1, 2, $coroutine->getId(), Coroutine::id()], $seen);
            $this->assertTrue(Coroutine::exists($coroutine->getId()));
            $this->assertSame(Coroutine::id(), Coroutine::pid($coroutine->getId()));
            SwooleCo::sleep(0.02);
            $this->assertFalse(Coroutine::exists($coroutine->getId()));
        });
    }

    public function test_a_failing_background_coroutine_is_logged_and_the_process_goes_on(): void
    {
        $this->co(function (): void {
            Coroutine::create(function (): void {
                SwooleCo::sleep(0.01);
                throw new LogicException('background boom');
            });
            new Coroutine(fn () => throw new LogicException('second'))->execute();

            SwooleCo::sleep(0.03);
            $this->assertSame(['second', 'background boom'], CoroutineLogSpy::$errors);
        });
    }

    public function test_a_broken_log_does_not_stop_the_process(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'co');
        $previous = ini_set('error_log', $file);
        CoroutineLogSpy::$broken = true;

        try {
            $this->co(fn () => Coroutine::create(fn () => throw new LogicException('unlogged')));
            $this->assertStringContainsString('unlogged', file_get_contents($file));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }

    public function test_a_coroutine_that_cannot_be_created(): void
    {
        $this->co(function (): void {
            Coroutine::set(['max_coroutine' => 1]);

            try {
                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessage('The coroutine could not be created');
                @Coroutine::create(fn () => null);
            } finally {
                Coroutine::set(['max_coroutine' => 100000]);
            }
        });
    }

    public function test_the_id_of_a_coroutine_not_started(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The coroutine has not been executed.');
        new Coroutine(fn () => null)->getId();
    }

    /* context ---------------------------------------------------------------- */

    public function test_a_child_gets_a_copy_of_the_context_and_its_own_is_deleted_at_the_end(): void
    {
        $this->co(function (): void {
            Context::put('user', 'parent');
            $app = App::getInstance();
            $app->scoped('scoped', static fn () => new Scoped());
            $parentScoped = $app->get('scoped');
            $seen = [];

            $id = Coroutine::create(function () use (&$seen, $app): void {
                $seen = [Context::get('user'), $app->get('scoped')];
                Context::put('user', 'child');
                SwooleCo::sleep(0.01);
            })->getId();

            $this->assertSame(['parent', $parentScoped], $seen);
            $this->assertSame('parent', Context::get('user'));
            SwooleCo::sleep(0.02);

            $this->assertArrayNotHasKey($id, new ReflectionProperty(Context::class, 'pool')->getValue());
            $this->assertArrayNotHasKey($id, new ReflectionProperty($app, 'scopedInstances')->getValue($app));
            Context::delete();
            $app->forgetScopedInstances();
        });
    }

    /* batch ----------------------------------------------------------------- */

    public function test_batch_runs_the_tasks_together_and_keeps_their_order(): void
    {
        $this->co(function (): void {
            $start = microtime(true);
            $results = Coroutine::batch([
                'slow' => function () {
                    SwooleCo::sleep(0.05);
                    return 1;
                },
                'fast' => fn () => 2,
                'also' => function () {
                    SwooleCo::sleep(0.05);
                    return Context::get('user');
                },
            ]);

            $this->assertSame(['slow' => 1, 'fast' => 2, 'also' => null], $results);
            $this->assertLessThan(0.09, microtime(true) - $start, 'at the same time');
            $this->assertSame([], Coroutine::batch([]));
        });
    }

    public function test_a_failed_task_keeps_the_other_results(): void
    {
        $this->co(function (): void {
            $error = $this->batchError(fn () => Coroutine::batch([
                'x' => fn () => throw new LogicException('boom'),
                'y' => fn () => 'ok',
            ]));

            $this->assertSame('1 coroutine(s) failed in batch (keys: x).', $error->getMessage());
            $this->assertSame(['x' => null, 'y' => 'ok'], $error->getResults());
            $this->assertSame('boom', $error->getException('x')->getMessage());
            $this->assertTrue($error->hasException('x'));
            $this->assertFalse($error->hasException('y'));
            $this->assertNull($error->getException('y'));
            $this->assertSame(['x'], array_keys($error->getExceptions()));
        });
    }

    public function test_a_task_too_slow_is_reported_and_its_result_does_not_change_later(): void
    {
        $this->co(function (): void {
            $error = $this->batchError(fn () => Coroutine::batch([
                'slow' => function () {
                    SwooleCo::sleep(0.1);
                    return 'late';
                },
                'fast' => fn () => 'f',
            ], 0.02));

            $this->assertInstanceOf(TimeoutException::class, $error->getException('slow'));
            $this->assertSame('Task [slow] did not finish within 0.02s.', $error->getException('slow')->getMessage());
            SwooleCo::sleep(0.15);
            $this->assertSame(['slow' => null, 'fast' => 'f'], $error->getResults());
            $this->assertSame(['slow'], array_keys($error->getExceptions()));
        });
    }

    public function test_dd_in_a_task_shows_its_dump(): void
    {
        $this->co(function (): void {
            foreach ([
                fn () => Coroutine::batch([fn () => throw new LogicException('other'), fn () => throw new DumperException('x')]),
                fn () => Coroutine::parallel(2, fn () => throw new DumperException('x')),
            ] as $run) {
                try {
                    $run();
                    $this->fail('It must throw.');
                } catch (DumperException $e) {
                    $this->assertSame(['x'], $e->vars);
                }
            }
        });
    }

    public function test_batch_outside_of_a_coroutine(): void
    {
        $this->assertSame([1, 2], Coroutine::batch([fn () => 1, fn () => 2]));
    }

    /* parallel -------------------------------------------------------------- */

    public function test_parallel_runs_the_function_n_times_at_once(): void
    {
        $this->co(function (): void {
            $ids = [];
            $start = microtime(true);
            Coroutine::parallel(3, function () use (&$ids): void {
                SwooleCo::sleep(0.05);
                $ids[] = Coroutine::id();
            });

            $this->assertCount(3, array_unique($ids));
            $this->assertLessThan(0.09, microtime(true) - $start);
            Coroutine::parallel(0, fn () => $this->fail('never'));
            Coroutine::parallel(-2, fn () => $this->fail('never'));
        });
    }

    public function test_parallel_throws_the_failures_to_its_caller(): void
    {
        $this->co(function (): void {
            $runs = 0;
            $error = $this->batchError(function () use (&$runs): void {
                Coroutine::parallel(4, function () use (&$runs): void {
                    $number = $runs++;
                    SwooleCo::sleep(0.01 * (4 - $number));
                    if ($number % 2 === 1) {
                        throw new LogicException("boom $number");
                    }
                });
            });

            $this->assertSame(4, $runs, 'the others are not stopped');
            $this->assertSame([1, 3], array_keys($error->getExceptions()));
            $this->assertSame('2 coroutine(s) failed in batch (keys: 1, 3).', $error->getMessage());
            $this->assertSame('boom 3', $error->getException(3)->getMessage());
        });
    }

    /* ids --------------------------------------------------------------------- */

    public function test_ids_outside_and_inside_of_coroutines(): void
    {
        $this->assertSame(-1, Coroutine::id());
        $this->assertFalse(Coroutine::exists());

        try {
            Coroutine::pid();
            $this->fail('It must throw.');
        } catch (RunningInNonCoroutineException $e) {
            $this->assertStringContainsString('parent coroutine', $e->getMessage());
        }

        $this->co(function (): void {
            $this->assertTrue(Coroutine::exists());
            $this->assertSame(0, Coroutine::pid(), 'a coroutine without parent');
            $this->assertSame(1, Coroutine::stats()['coroutine_num']);

            $this->expectException(CoroutineDestroyedException::class);
            $this->expectExceptionMessage('Coroutine #99999 has been destroyed.');
            Coroutine::pid(99999);
        });
    }

    public function test_yield_and_resume(): void
    {
        $this->co(function (): void {
            $steps = [];
            $id = Coroutine::create(function () use (&$steps): void {
                $steps[] = 'paused';
                Coroutine::yield();
                $steps[] = 'resumed';
            })->getId();

            $steps[] = 'parent';
            Coroutine::resumeById($id);
            $this->assertSame(['paused', 'parent', 'resumed'], $steps);
        });
    }

    public function test_deferred_functions_run_at_the_end_in_reverse_order(): void
    {
        $steps = [];
        $this->co(function () use (&$steps): void {
            Coroutine::defer(function () use (&$steps): void {
                $steps[] = 'first';
            });
            Coroutine::defer(function () use (&$steps): void {
                $steps[] = 'second';
            });
            $steps[] = 'body';
        });

        $this->assertSame(['body', 'second', 'first'], $steps);
    }

    /* channel, wait group, timer -------------------------------------------- */

    public function test_channel(): void
    {
        $this->co(function (): void {
            $channel = Channel::create(2);
            $this->assertInstanceOf(Channel::class, $channel);
            $this->assertSame(2, $channel->getCapacity());
            $this->assertSame(1, Channel::create()->getCapacity());

            $channel->push('a');
            $this->assertSame(1, $channel->getLength());
            $this->assertSame('a', $channel->pop(0.01));
            $this->assertFalse($channel->isTimeout());

            $this->assertFalse($channel->pop(0.01));
            $this->assertTrue($channel->isTimeout());
            $this->assertTrue($channel->isAvailable());
            $this->assertFalse($channel->isClosing());

            $this->assertTrue($channel->close());
            $this->assertTrue($channel->isClosing());
            $this->assertFalse($channel->isAvailable());
            $this->assertFalse($channel->isTimeout());
        });
    }

    public function test_a_channel_closed_while_a_coroutine_waits(): void
    {
        $this->co(function (): void {
            $channel = new Channel(1);
            Coroutine::create(function () use ($channel): void {
                SwooleCo::sleep(0.01);
                // Closed by Swoole itself, not by close() of this class.
                new \ReflectionMethod(\Swoole\Coroutine\Channel::class, 'close')->invoke($channel);
            });

            $start = microtime(true);
            $this->assertFalse($channel->pop(1.0));
            $this->assertLessThan(0.5, microtime(true) - $start);
            $this->assertTrue($channel->isClosing());
            $this->assertFalse($channel->isTimeout());
        });
    }

    public function test_wait_group(): void
    {
        $this->co(function (): void {
            $group = WaitGroup::create();
            $this->assertInstanceOf(WaitGroup::class, $group);
            $group->add(2);
            $done = 0;

            foreach ([0.01, 0.02] as $delay) {
                Coroutine::create(function () use ($group, $delay, &$done): void {
                    SwooleCo::sleep($delay);
                    $done++;
                    $group->done();
                });
            }

            $this->assertTrue($group->wait(1.0));
            $this->assertSame(2, $done);
        });
    }

    public function test_timers(): void
    {
        $this->co(function (): void {
            $calls = [];
            $once = Timer::timeout(function (string $name) use (&$calls): void {
                $calls[] = $name;
            }, 5, ['once']);
            $tick = Timer::interval(function (int $id, string $name) use (&$calls): void {
                $calls[] = $name;
            }, 10, ['tick']);
            $other = Timer::timeout(fn () => $calls[] = 'cleared', 30);

            $this->assertTrue(Timer::exists($tick));
            SwooleCo::sleep(0.035);
            $this->assertTrue(Timer::clear($tick));
            $this->assertFalse(Timer::exists($tick));
            $this->assertFalse(Timer::exists($once));
            $this->assertTrue(Timer::clearAll());
            SwooleCo::sleep(0.02);

            $this->assertSame('once', $calls[0]);
            $this->assertSame(['tick', 'tick', 'tick'], array_slice($calls, 1));
            $this->assertIsInt($other);
        });
    }
}
