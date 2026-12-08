<?php

namespace Ryra\Core\Event\Facade;

use Ryra\Core\Support\Facade;

/**
 * @method static ?object dispatch(string|object $event, array $payload = []) Dispatch an event. Pass the class name or event object.
 * @method static array getListenersForEvent(string|object $event) Gets the list of listeners registered for the event.
 * @method static \Ryra\Core\Contracts\Event\EventDispatcher listen(string $event, array|callable $callable) Register listener for event (wildcard '*' supported).
 * @method static \Ryra\Core\Contracts\Event\EventDispatcher subscriber(string $subscriber) Registers all subscribers.
 * @method static void clearListeners(string $event) Clears all listeners of an event.
 *
 * @see \Ryra\Core\Event\EventManager
 */
class Event extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'events';
    }
}