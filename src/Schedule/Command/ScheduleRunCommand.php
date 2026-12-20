<?php

namespace Ryra\Core\Schedule\Command;

use DateTimeImmutable;
use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Attributes\Option;
use Ryra\Core\Console\Command;
use Ryra\Core\Container\Inject;
use Ryra\Core\Schedule\ScheduleEntry;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleResult;
use Ryra\Core\Schedule\ScheduleWorker;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * php ryra schedule:run [--only=name]
 *
 * Run all schedules due in the current minute once, then exit.
 */
#[AsCommand(
    name: 'schedule:run',
    description: 'Run due scheduled tasks once and exit'
)]
class ScheduleRunCommand extends Command
{
    #[Inject()]
    private ScheduleManager $manager;

    #[Inject()]
    private ScheduleWorker $worker;

    #[Option('Only run schedules whose name contains this value')]
    private string $only = '';

    private bool $failed = false;

    /**
     * The exit code is all that cron and monitoring see.
     */
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->failed = false;
        $exitCode = parent::execute($input, $output);

        return $this->failed ? self::FAILURE : $exitCode;
    }

    public function handle(): void
    {
        $now = new DateTimeImmutable('now');
        $due = $this->manager->due($now);

        if ($this->only !== '') {
            $only = $this->only;
            $due = \array_filter(
                $due,
                static fn (ScheduleEntry $entry, string $key): bool => $key === $only
                    || $entry->name() === $only
                    || \str_contains($entry->name(), $only)
                    || \str_contains($key, $only),
                \ARRAY_FILTER_USE_BOTH,
            );
        }

        if ($due === []) {
            $this->comment('No scheduled tasks are due at ' . $now->format('Y-m-d H:i:s') . '.');

            return;
        }

        $this->line(
            '<info>Running</info> ' . \count($due) . ' scheduled task(s) at ' . $now->format('Y-m-d H:i:s') . '...'
        );

        $this->worker->runEntries(
            $due,
            fn (ScheduleResult $result) => $this->report($result),
            function (ScheduleEntry $entry, string $reason): void {
                $this->warning("↷ Skipped {$entry->name()} ({$reason})");
            },
        );
    }

    private function report(ScheduleResult $result): void
    {
        $name = $result->entry->name();
        $duration = \number_format($result->durationMs, 2) . 'ms';

        if ($result->failed()) {
            $this->failed = true;
            $this->error("✖ {$name} failed after {$duration}: " . $result->exception->getMessage());

            return;
        }

        $this->line("✔ {$name} ran in {$duration}");
    }
}
