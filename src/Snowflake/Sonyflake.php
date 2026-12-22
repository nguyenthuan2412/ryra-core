<?php

namespace Ryra\Core\Snowflake;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Sony's layout: 39 bits of 10 ms units since the start time (174 years), 16 bits of machine,
 * 8 bits of sequence (256 ids per 10 ms and machine).
 */
class Sonyflake extends Snowflake
{
    public const int MAX_TIMESTAMP_LENGTH = 39;
    public const int MAX_MACHINEID_LENGTH = 16;
    public const int MAX_SEQUENCE_LENGTH = 8;
    public const int MAX_SEQUENCE_SIZE = (1 << self::MAX_SEQUENCE_LENGTH) - 1;

    /**
     * @throws InvalidArgumentException When the machine id does not fit in 16 bits
     */
    public function __construct(protected int $machineId = 0)
    {
        $max = (1 << self::MAX_MACHINEID_LENGTH) - 1;

        if ($machineId < 0 || $machineId > $max) {
            throw new InvalidArgumentException("Invalid machine ID, must be between 0 ~ {$max}.");
        }

        parent::__construct(0, 0);
    }

    public function id(): string
    {
        $this->getWorkerId();

        [$unit, $sequence] = $this->reserve(max($this->elapsedTime($this->getCurrentMillisecond()), $this->lastTime));

        $this->lastTime = max($this->lastTime, $unit);

        return $this->buildId($unit, $sequence);
    }

    public function idForTimestamp(int|DateTimeInterface $timestamp): string
    {
        $time = $timestamp instanceof DateTimeInterface ? (int) $timestamp->format('Uv') : $timestamp;

        if ($time < $this->getStartTimeStamp()) {
            throw new SnowflakeException('The provided timestamp cannot be earlier than the start time');
        }

        $this->getWorkerId();

        return $this->buildId(...$this->reserve($this->elapsedTime($time)));
    }

    /**
     * @return array{sequence: string|int, machineid: string|int, timestamp: string|int}
     */
    public function parseId(string $id, bool $transform = false): array
    {
        $id = (int) $id;

        $parts = [
            'sequence'  => [$id & self::MAX_SEQUENCE_SIZE, self::MAX_SEQUENCE_LENGTH],
            'machineid' => [($id >> self::MAX_SEQUENCE_LENGTH) & ((1 << self::MAX_MACHINEID_LENGTH) - 1), self::MAX_MACHINEID_LENGTH],
            'timestamp' => [$id >> (self::MAX_SEQUENCE_LENGTH + self::MAX_MACHINEID_LENGTH), 0],
        ];

        return array_map(
            static fn (array $part) => $transform ? $part[0] : str_pad(decbin($part[0]), $part[1], '0', STR_PAD_LEFT),
            $parts,
        );
    }

    /**
     * @throws SnowflakeException When the start time is in the future, or too far in the past
     */
    public function setStartTimeStamp(int $millisecond): static
    {
        $now = $this->getCurrentMillisecond();

        if ($now < $millisecond) {
            throw new SnowflakeException('The start time cannot be greater than the current time');
        }

        if (intdiv($now - $millisecond, 10) > (1 << self::MAX_TIMESTAMP_LENGTH) - 1) {
            throw new SnowflakeException('Exceeding the maximum life cycle of the algorithm');
        }

        $this->startTime = $millisecond;

        return $this;
    }

    public function getMachineId(): int
    {
        return $this->machineId;
    }

    /**
     * @throws SnowflakeException When the time no longer fits in the id
     */
    protected function buildId(int $time, int $sequence): string
    {
        if ($time > (1 << self::MAX_TIMESTAMP_LENGTH) - 1) {
            throw new SnowflakeException('Exceeding the maximum life cycle of the algorithm');
        }

        return (string) (($time << (self::MAX_MACHINEID_LENGTH + self::MAX_SEQUENCE_LENGTH))
            | ($this->machineId << self::MAX_SEQUENCE_LENGTH)
            | $sequence);
    }

    /**
     * 10 ms units since the start time.
     */
    private function elapsedTime(int $millisecond): int
    {
        return intdiv($millisecond - $this->getStartTimeStamp(), 10);
    }
}
