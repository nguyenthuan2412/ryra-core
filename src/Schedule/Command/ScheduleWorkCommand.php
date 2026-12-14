<?php

namespace Ryra\Core\Schedule\Command;

use DateTimeImmutable;
use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Command;
use Ryra\Core\Container\Inject;
use Ryra\Core\Schedule\ScheduleEntry;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleResult;
use Ryra\Core\Schedule\ScheduleWorker;

/**
 * php ryra schedule:work
 *
 * Keep the process alive and use a Swoole timer to check due schedules
 * every minute (aligned to the start of each minute). Press Ctrl+C to stop.
 */
#[AsCommand(
    name: 'schedule:work',
    description: 'Run scheduler continuously and check every minute'
)]
class ScheduleWorkCommand extends Command
{
    #[Inject()]
    private ScheduleManager $manager;

    #[Inject()]
    private ScheduleWorker $worker;

    public bool $runInCoroutine = false;

    public function handle(): void
    {
        $count = \count($this->manager->all());

        $this->line(
            "<info>Schedule worker</info> started with <comment>{$count}</comment> task(s). Press Ctrl+C to stop."
        );

        $this->worker->work(
            onTick: function (DateTimeImmutable $now, array $due): void {
                if ($due === []) {
                    return;
                }

                $this->line(
                    '[<comment>' . $now->format('Y-m-d H:i:s') . '</comment>] Running '
                    . \count($due) . ' scheduled task(s)...'
                );
            },
            onResult: fn (ScheduleResult $result) => $this->report($result),
            onSkip: function (ScheduleEntry $entry, string $reason): void {
                $this->warning("↷ Skipped {$entry->name()} ({$reason})");
            },
        );

        $this->line('Schedule worker stopped.');
    }

    private function report(ScheduleResult $result): void
    {
        $name = $result->entry->name();
        $duration = \number_format($result->durationMs, 2) . 'ms';

        if ($result->failed()) {
            $this->error("✖ {$name} failed after {$duration}: " . $result->exception->getMessage());

            return;
        }

        $this->line("✔ {$name} ran in {$duration}");
    }
}
