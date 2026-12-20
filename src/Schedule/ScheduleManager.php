<?php

namespace Ryra\Core\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use Ryra\Core\App;
use Ryra\Core\Schedule\Attributes\Schedule as ScheduleAttribute;

class ScheduleManager
{
    /** @var array<string, ScheduleEntry> */
    private array $schedules = [];

    /** @var array<class-string, true> */
    private array $registeredClasses = [];

    /** @var (\Closure(class-string): object)|null */
    private ?\Closure $resolver = null;

    public function __construct(protected ?App $app = null, ?callable $resolver = null)
    {
        $this->resolver = $resolver !== null ? $resolver(...) : null;
    }

    /**
     * Discover every method marked with #[Schedule] on the given class.
     */
    public function register(string $scheduleClass): static
    {
        if (!\class_exists($scheduleClass)) {
            throw new InvalidArgumentException("Schedule class \"{$scheduleClass}\" does not exist.");
        }

        if (isset($this->registeredClasses[$scheduleClass])) {
            return $this;
        }

        $reflection = new ReflectionClass($scheduleClass);
        $schedules = $this->schedules;

        foreach ($reflection->getMethods() as $method) {
            /** @var ReflectionAttribute[] $attributes */
            $attributes = $method->getAttributes(ScheduleAttribute::class, ReflectionAttribute::IS_INSTANCEOF);

            foreach ($attributes as $attribute) {
                /** @var ScheduleAttribute $schedule */
                $schedule = $attribute->newInstance();
                $baseName = $schedule->name ?? $scheduleClass . '::' . $method->getName();
                $key = $this->uniqueKey($schedules, $baseName, $schedule->cron);

                $schedules[$key] = new ScheduleEntry(
                    key: $key,
                    class: $scheduleClass,
                    method: $method->getName(),
                    schedule: $schedule,
                    expression: new CronExpression($schedule->cron),
                );
            }
        }

        // All or nothing: an invalid schedule must not leave the others of its class registered.
        $this->schedules = $schedules;
        $this->registeredClasses[$scheduleClass] = true;

        return $this;
    }

    public function add(ScheduleEntry $entry): static
    {
        $this->schedules[$entry->key] = $entry;

        return $this;
    }

    /**
     * @return array<string, ScheduleEntry>
     */
    public function all(): array
    {
        return $this->schedules;
    }

    public function has(string $key): bool
    {
        return isset($this->schedules[$key]);
    }

    public function get(string $key): ?ScheduleEntry
    {
        return $this->schedules[$key] ?? null;
    }

    /**
     * Schedules that should run at the given minute.
     *
     * @return array<string, ScheduleEntry>
     */
    public function due(?DateTimeInterface $now = null): array
    {
        $now ??= new DateTimeImmutable('now');
        $due = [];

        foreach ($this->schedules as $key => $entry) {
            if ($entry->isDue($now)) {
                $due[$key] = $entry;
            }
        }

        return $due;
    }

    /**
     * Resolve the schedule class and invoke the attributed method.
     */
    public function execute(ScheduleEntry $entry): ScheduleResult
    {
        $startedAt = new DateTimeImmutable('now');
        $start = \hrtime(true);

        try {
            $instance = $this->resolve($entry->class);
            $method = new ReflectionMethod($instance, $entry->method);
            $value = $method->invoke($instance);

            return new ScheduleResult(
                entry: $entry,
                value: $value,
                exception: null,
                durationMs: (\hrtime(true) - $start) / 1_000_000,
                startedAt: $startedAt,
            );
        } catch (\Throwable $e) {
            return new ScheduleResult(
                entry: $entry,
                value: null,
                exception: $e,
                durationMs: (\hrtime(true) - $start) / 1_000_000,
                startedAt: $startedAt,
            );
        }
    }

    public function clear(): static
    {
        $this->schedules = [];
        $this->registeredClasses = [];

        return $this;
    }

    private function resolve(string $class): object
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($class);
        }

        $app = $this->app ?? App::getInstance();

        return $app->has($class) ? $app->get($class) : App::make($class);
    }

    /**
     * @param array<string, ScheduleEntry> $schedules
     */
    private function uniqueKey(array $schedules, string $baseName, string $cron): string
    {
        if (!isset($schedules[$baseName])) {
            return $baseName;
        }

        $candidate = $baseName . ' [' . $cron . ']';
        $index = 2;
        while (isset($schedules[$candidate])) {
            $candidate = $baseName . ' [' . $cron . '] #' . $index++;
        }

        return $candidate;
    }
}
