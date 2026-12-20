<?php

namespace Ryra\Core\Schedule;

use Ryra\Core\Container\ServiceProvider;
use Ryra\Core\Schedule\Command\ScheduleListCommand;
use Ryra\Core\Schedule\Command\ScheduleRunCommand;
use Ryra\Core\Schedule\Command\ScheduleWorkCommand;

class ScheduleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('schedule', fn ($app) => new ScheduleManager($app));
        $this->app->alias('schedule', ScheduleManager::class);

        $this->app->singleton('schedule.worker', fn ($app) => new ScheduleWorker(
            $app->get('schedule'),
            lock: new ScheduleLock(static fn () => $app->storagePath(\join_paths('runtime', 'schedule'))),
        ));
        $this->app->alias('schedule.worker', ScheduleWorker::class);
    }

    public function boot(): void
    {
        $console = $this->app->get('console');
        $console->register(ScheduleListCommand::class);
        $console->register(ScheduleRunCommand::class);
        $console->register(ScheduleWorkCommand::class);

        $this->app->get('module.manager')->addExtend('schedules', function (mixed $schedules) {
            foreach ((array) $schedules as $schedule) {
                $this->app->get('schedule')->register($schedule);
            }
        });
    }
}
