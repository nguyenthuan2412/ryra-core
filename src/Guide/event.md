# Event

Events help separate subprocesses from the main thread. For example, after registering an account, we send a welcome email and log, but the registration service does not need to know those two things.

## 1. Create event class

Event is a normal class, containing data that needs to be transmitted:

```php
<?php

namespace Ryra\Modules\User\Events;

use Ryra\Core\Event\Dispatchable;

class UserRegistered
{
    use Dispatchable;   // optional, which calls UserRegistered::dispatch(...)

    public function __construct(
        public readonly int $userId,
        public readonly string $email,
    ) {}
}
```

## 2. Create listener

Listener is a class that has a processing method. This method receives event as parameter:

```php
<?php

namespace Ryra\Modules\User\Listeners;

use Ryra\Modules\User\Events\UserRegistered;

class SendWelcomeEmail
{
    public function handle(UserRegistered $event): void
    {
        // send email to $event->email
    }
}
```

The listener is created with `App::make()`, so the listener's constructor is also injected with the service as usual.

## 3. Register listeners

Register in `boot()` of the module's service provider:

```php
use Ryra\Core\Event\Facade\Event;

public function boot(): void
{
    // Format [class, method]
    Event::listen(UserRegistered::class, [SendWelcomeEmail::class, 'handle']);

    // Or closure
    Event::listen(UserRegistered::class, function (UserRegistered $event) {
        Log::info('User registered', ['id' => $event->userId]);
    });
}
```

> `listen()` only accepts **closure** or **array `[Class::class, 'method']`**. Passing a plain class name like `SendWelcomeEmail::class` will cause the error `TypeError`.

### Subscriber: collect many listeners into one class

```php
use Ryra\Core\Contracts\Event\EventSubscriber;

class UserEventSubscriber implements EventSubscriber
{
    public static function getSubscribedEvents(): array
    {
        return [
            UserRegistered::class => 'onRegistered',
            UserDeleted::class    => ['onDeleted', 'cleanup'],  // many methods
        ];
    }

    public function onRegistered(UserRegistered $event): void { /* ... */ }
    public function onDeleted(UserDeleted $event): void { /* ... */ }
    public function cleanup(UserDeleted $event): void { /* ... */ }
}

// In provider's boot()
Event::subscriber(UserEventSubscriber::class);
```

## 4. Broadcast events

```php
use Ryra\Core\Event\Facade\Event;

Event::dispatch(new UserRegistered($user->id, $user->email));

// If event uses trait Dispatchable
UserRegistered::dispatch($user->id, $user->email);
UserRegistered::dispatchIf($isNew, $user->id, $user->email);
UserRegistered::dispatchUnless($isImport, $user->id, $user->email);
```

### String event (no class needed)

```php
Event::listen('order.paid', function (int $orderId) { /* ... */ });

Event::dispatch('order.paid', [$orderId]);   // payload passed as listener parameter
```

## 5. Remember

- Listeners run **synchronously**, in order of registration, within the current request. For long runs (sending emails, calling APIs), it can run in the background using `Ryra\Core\Coroutine\Coroutine::create(fn () => ...)`.
- The listener returning `false` will **stop** the following listeners.
- `Event::clearListeners(UserRegistered::class)` deletes all listeners of an event.
- You should register the listener according to the correct event name (class name), do not use the characters `*`.
