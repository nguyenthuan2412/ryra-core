<?php

namespace Ryra\Core\Snowflake\Facade;

use Ryra\Core\Support\Facade;

/**
 * @method static string id()
 * @method static string idForTimestamp(int|\DateTimeInterface $timestamp)
 * @method static array parseId(string $id, bool $transform = false)
 * @method static int getCurrentMillisecond()
 * @method static \Ryra\Core\Snowflake\Snowflake setStartTimeStamp(int $millisecond)
 * @method static int getStartTimeStamp()
 * @method static \Ryra\Core\Snowflake\Snowflake setSequenceResolver(\Closure|\Ryra\Core\Snowflake\SequenceResolver $sequence)
 * @method static null|\Closure|\Ryra\Core\Snowflake\SequenceResolver getSequenceResolver()
 * @method static \Ryra\Core\Snowflake\SequenceResolver getDefaultSequenceResolver()
 * @method static int getDatacenterId()
 * @method static int getWorkerId()
 *
 * @see \Ryra\Core\Snowflake\Snowflake
 */
class Snowflake extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'snowflake';
    }
}
