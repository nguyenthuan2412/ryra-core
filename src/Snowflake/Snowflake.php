<?php

namespace Ryra\Core\Snowflake;

use Closure;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * 64-bit ids that grow with time: 41 bits of milliseconds since the start time, 5 bits of
 * datacenter, 5 bits of worker, 12 bits of sequence (4096 ids per millisecond and worker).
 *
 * The layout and the default start time are those of godruoyi/php-snowflake, so ids made
 * before keep their meaning and stay below the new ones.
 */
class Snowflake
{
    public const int MAX_TIMESTAMP_LENGTH = 41;
    public const int MAX_DATACENTER_LENGTH = 5;
    public const int MAX_WORKID_LENGTH = 5;
    public const int MAX_SEQUENCE_LENGTH = 12;
    public const int MAX_SEQUENCE_SIZE = (1 << self::MAX_SEQUENCE_LENGTH) - 1;

    /** 2019-08-08 08:08:08 UTC, in milliseconds. */
    public const int DEFAULT_START_TIME = 1565251688000;

    protected int $datacenter;

    /** @var int|Closure(): int */
    protected int|Closure $worker;

    /** The worker id, and the process it was resolved in. */
    protected ?int $workerId = null;

    protected ?int $pid = null;

    protected SequenceResolver|Closure|null $sequence = null;

    protected ?int $startTime = null;

    protected ?SequenceResolver $defaultSequenceResolver = null;

    /** The latest time unit used: the clock going back never takes the ids back with it. */
    protected int $lastTime = 0;

    /**
     * @param int|Closure(): int $workerId A closure is called again in each process, so a
     *        generator made before Swoole forks its workers gets each worker's own id.
     *        A negative datacenter or worker id picks a random one.
     *
     * @throws InvalidArgumentException When an id does not fit in its bits
     */
    public function __construct(int $datacenter = -1, int|Closure $workerId = -1)
    {
        $this->datacenter = static::node($datacenter, static::MAX_DATACENTER_LENGTH, 'datacenter');
        $this->worker     = $workerId;
    }

    public function id(): string
    {
        // Resolved first: in a new process it resets the counters.
        $this->getWorkerId();

        [$time, $sequence] = $this->reserve(max($this->getCurrentMillisecond(), $this->lastTime));

        // A resolver doing I/O lets other coroutines run meanwhile: never move back.
        $this->lastTime = max($this->lastTime, $time);

        return $this->buildId($time, $sequence);
    }

    /**
     * An id for another moment, for example to fill in old rows in time order.
     *
     * @throws SnowflakeException When the moment is before the start time
     */
    public function idForTimestamp(int|DateTimeInterface $timestamp): string
    {
        $time = $timestamp instanceof DateTimeInterface ? (int) $timestamp->format('Uv') : $timestamp;

        if ($time < $this->getStartTimeStamp()) {
            throw new SnowflakeException('The provided timestamp cannot be earlier than the start time');
        }

        $this->getWorkerId();

        return $this->buildId(...$this->reserve($time));
    }

    /**
     * The parts of an id: as binary strings, or as numbers with $transform.
     *
     * @return array{timestamp: string|int, sequence: string|int, workerid: string|int, datacenter: string|int}
     */
    public function parseId(string $id, bool $transform = false): array
    {
        $id = (int) $id;

        $parts = [
            'timestamp'  => [$id >> (self::MAX_SEQUENCE_LENGTH + self::MAX_WORKID_LENGTH + self::MAX_DATACENTER_LENGTH), 0],
            'sequence'   => [$id & self::MAX_SEQUENCE_SIZE, self::MAX_SEQUENCE_LENGTH],
            'workerid'   => [($id >> self::MAX_SEQUENCE_LENGTH) & ((1 << self::MAX_WORKID_LENGTH) - 1), self::MAX_WORKID_LENGTH],
            'datacenter' => [($id >> (self::MAX_SEQUENCE_LENGTH + self::MAX_WORKID_LENGTH)) & ((1 << self::MAX_DATACENTER_LENGTH) - 1), self::MAX_DATACENTER_LENGTH],
        ];

        return array_map(
            static fn (array $part) => $transform ? $part[0] : str_pad(decbin($part[0]), $part[1], '0', STR_PAD_LEFT),
            $parts,
        );
    }

    public function getCurrentMillisecond(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * @throws SnowflakeException When the start time is in the future, or too far in the past
     */
    public function setStartTimeStamp(int $millisecond): static
    {
        $elapsed = $this->getCurrentMillisecond() - $millisecond;

        if ($elapsed < 0) {
            throw new SnowflakeException('The start time cannot be greater than the current time');
        }

        if ($elapsed > (1 << static::MAX_TIMESTAMP_LENGTH) - 1) {
            throw new SnowflakeException(sprintf(
                'The current microtime - starttime is not allowed to exceed -1 ^ (-1 << %d), You can reset the start time to fix this',
                static::MAX_TIMESTAMP_LENGTH
            ));
        }

        $this->startTime = $millisecond;

        return $this;
    }

    public function getStartTimeStamp(): int
    {
        return $this->startTime ?? self::DEFAULT_START_TIME;
    }

    /**
     * @param SequenceResolver|Closure(int): int $sequence
     */
    public function setSequenceResolver(Closure|SequenceResolver $sequence): static
    {
        $this->sequence = $sequence;

        return $this;
    }

    public function getSequenceResolver(): null|Closure|SequenceResolver
    {
        return $this->sequence;
    }

    public function getDefaultSequenceResolver(): SequenceResolver
    {
        return $this->defaultSequenceResolver ??= new MemorySequenceResolver();
    }

    public function getDatacenterId(): int
    {
        return $this->datacenter;
    }

    /**
     * @throws InvalidArgumentException When the worker id does not fit in its bits
     */
    public function getWorkerId(): int
    {
        if ($this->pid !== getmypid()) {
            // A new process (a forked Swoole worker): its own worker id and its own counters.
            $this->workerId                = static::node($this->worker instanceof Closure ? ($this->worker)() : $this->worker, static::MAX_WORKID_LENGTH, 'worker');
            $this->pid                     = getmypid();
            $this->defaultSequenceResolver = null;
        }

        return $this->workerId;
    }

    /**
     * The first time unit from $time that still has a sequence number free, and that number.
     *
     * @return array{0: int, 1: int}
     */
    protected function reserve(int $time): array
    {
        while (($sequence = $this->callResolver($time)) > static::MAX_SEQUENCE_SIZE) {
            // This unit is used up: borrow the next one instead of waiting for the clock.
            $time++;
        }

        return [$time, $sequence];
    }

    /**
     * @throws SnowflakeException When the time no longer fits in the id
     */
    protected function buildId(int $time, int $sequence): string
    {
        $elapsed = $time - $this->getStartTimeStamp();

        if ($elapsed > (1 << static::MAX_TIMESTAMP_LENGTH) - 1) {
            throw new SnowflakeException('Exceeding the maximum life cycle of the algorithm');
        }

        return (string) (($elapsed << (self::MAX_DATACENTER_LENGTH + self::MAX_WORKID_LENGTH + self::MAX_SEQUENCE_LENGTH))
            | ($this->datacenter << (self::MAX_WORKID_LENGTH + self::MAX_SEQUENCE_LENGTH))
            | ($this->getWorkerId() << self::MAX_SEQUENCE_LENGTH)
            | $sequence);
    }

    protected function callResolver(int $time): int
    {
        $resolver = $this->getSequenceResolver() ?? $this->getDefaultSequenceResolver();

        return $resolver instanceof SequenceResolver ? $resolver->sequence($time) : $resolver($time);
    }

    /**
     * @throws InvalidArgumentException
     */
    protected static function node(int $id, int $bits, string $name): int
    {
        $max = (1 << $bits) - 1;

        if ($id < 0) {
            return random_int(0, $max);
        }

        if ($id > $max) {
            throw new InvalidArgumentException("The {$name} id must be between 0 and {$max}, {$id} given.");
        }

        return $id;
    }
}
