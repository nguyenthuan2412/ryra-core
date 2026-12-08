# Use Core's available Services

## Dependency Injection
```php
// Take from container
$service = App::service(SomeClass::class);

// Or inject via constructor (in controller/service)
public function __construct(
    private SomeServiceInterface $service
) {}
```

## Snowflake ID
```php
$id = Snowflake::id(); // Generate unique ID, usable for distributed systems
```

## Hashing
```php
$hash = Hash::make($password);           // Hash the password
$check = Hash::check($password, $hash);  // Check password
```

## Event
```php
// Broadcast events
Event::dispatch(new UserRegistered($user));

// Listen to events (registered in provider's boot())
Event::listen(UserRegistered::class, [SendWelcomeEmailListener::class, 'handle']);
```

Details: [event.md](event.md)

## Cache (Redis)
```php
Cache::set('key', $value, 3600);    // Save for 1 hour
Cache::get('key');                   // Read
Cache::delete('key');                // Delete
Cache::remember('key', 3600, fn() => db query); // If there is a cache, read it, if not, run the function and save
```

Details: [cache.md](cache.md)

## Redis
```php
$redis = Redis::connection();
$redis->set('key', 'value');
$redis->get('key');
```

Details: [cache.md](cache.md#3-redis)

## Ghi log
```php
Log::info('User created', ['id' => $id]);
Log::error('Something failed', ['exception' => $e]);
Log::warning('Deprecated method used');
```

Details: [log.md](log.md)

## Send email
```php
use Ryra\Core\Mail\Facade\Mail;

Mail::to('user@example.com')
    ->subject('Hello')
    ->html('<p>Content</p>')
    ->send();

Mail::to('user@example.com')->subject('Hello')->view('@user/mails/welcome.twig', ['name' => 'An'])->send();
```

Details: [mail.md](mail.md)

## Context: unique data of the current request

`Context` stores data **separately for each request (coroutine)**. This is a safe place to hold request information, instead of the `static` variable or singleton property.

```php
use Ryra\Core\Context\Context;

// Usually recorded in middleware, for example after authentication
Context::put('tenant.id', $tenantId);
Context::push('trace', 'auth-ok');       // add to array

// Read anywhere in the same request
Context::get('tenant.id');
Context::get('tenant.plan', 'free');     // with default value
Context::has('tenant.id');
```

- Data is automatically deleted when the request ends.
- The child coroutine created with `Ryra\Core\Coroutine\Coroutine::create()` receives a **copy** of the parent coroutine's Context (editing in the child does not affect the parent). Created with pure `go()` or `\Swoole\Coroutine::create()` **doesn't** have Context.
- Core does not automatically write user information to Context. To get the currently logged in user, use `auth()->user()` (see [core/Auth/README.md](../Auth/README.md)).

## Remember
- All core services are available via the facade
- In controllers/services, priority should be given to injecting via constructor (see [container.md](container.md))
- The request's private data is saved to `Context`, not to the variable `static` or singleton.
