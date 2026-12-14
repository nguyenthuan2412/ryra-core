<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Model\Traits;

use Ryra\Core\Contracts\Event\EventDispatcher;
use Ryra\Core\Database\Metadata\MetadataCache;
use Ryra\Core\Event\NullDispatcher;

trait HasEvents
{
    protected static ?EventDispatcher $eventDispatcher = null;

    /**
     * Per-instance dispatcher override, used by withoutEvents()/saveQuietly().
     */
    protected ?EventDispatcher $localEventDispatcher = null;

    public static function setEventDispatcher(EventDispatcher $eventDispatcher): void
    {
        static::$eventDispatcher = $eventDispatcher;

        // Metadata may have been built before a dispatcher was available.
        MetadataCache::registerAll($eventDispatcher);
    }

    public static function getEventDispatcher(): ?EventDispatcher
    {
        return static::$eventDispatcher;
    }

    public static function unsetEventDispatcher(): void
    {
        static::$eventDispatcher = null;
    }

    /**
     * Build the dispatcher event name for this model class.
     */
    public static function eventName(string $event): string
    {
        return 'model:'.static::class.'.'.$event;
    }

    /**
     * Resolve the dispatcher for this model instance.
     */
    protected function dispatcher(): EventDispatcher
    {
        // Resolving metadata registers the model-declared #[Event] listeners.
        static::metadata();

        return $this->localEventDispatcher
            ?? static::$eventDispatcher
            ?? new NullDispatcher();
    }

    public function withoutEvents(callable $callback): mixed
    {
        $previous = $this->localEventDispatcher;

        $this->localEventDispatcher = new NullDispatcher();

        try {
            return $callback();
        } finally {
            $this->localEventDispatcher = $previous;
        }
    }

    public function saveQuietly(): bool
    {
        return $this->withoutEvents(fn () => $this->save());
    }

    public function deleteQuietly(): bool
    {
        return $this->withoutEvents(fn () => $this->delete());
    }

    protected function fireModelEvent(string $event): void
    {
        $this->dispatcher()->dispatch(static::eventName($event), [$this]);
    }

    /**
     * Determine whether the given model event has any listeners.
     */
    protected function shouldFireModelEvent(string $event): bool
    {
        return $this->dispatcher()->getListenersForEvent(static::eventName($event)) !== [];
    }
}
