<?php

namespace Ryra\Core\Schedule\Command;

use Ryra\Core\Console\Attributes\AsCommand;
use Ryra\Core\Console\Command;
use Ryra\Core\Container\Inject;
use Ryra\Core\Schedule\ScheduleEntry;
use Ryra\Core\Schedule\ScheduleManager;

/**
 * php ryra schedule:list
 *
 * Show all registered schedules as a table.
 */
#[AsCommand(
    name: 'schedule:list',
    description: 'List all registered schedules'
)]
class ScheduleListCommand extends Command
{
    #[Inject()]
    private ScheduleManager $manager;

    public bool $runInCoroutine = false;

    public function handle(): void
    {
        $schedules = $this->manager->all();
        \ksort($schedules);

        $this->line('<info>Registered schedules</info> (' . \count($schedules) . ')');

        if ($schedules === []) {
            $this->comment('No schedules registered.');

            return;
        }

        $rows = [];
        foreach ($schedules as $entry) {
            $rows[] = $this->row($entry);
        }

        $this->table(
            ['Name', 'Cron', 'Timezone', 'Handler', 'Without overlap'],
            $rows,
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
     */
    private function row(ScheduleEntry $entry): array
    {
        return [
            $entry->name(),
            $entry->cron(),
            $entry->schedule->timezone ?? \date_default_timezone_get(),
            $entry->class . '::' . $entry->method,
            $entry->withoutOverlapping() ? 'yes' : 'no',
        ];
    }
}
