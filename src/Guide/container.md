# Container & Service Provider

Containers manage the creation of objects (services) and passing them to where they are needed (dependency injection). Service Provider is where you register the service into the container.

---

## 1. The most important rule

> **Container only injects registered classes.**
>
> If the controller's constructor requires `BookService` and you have not registered `BookService` in a provider, that parameter will receive `null` and PHP reports `TypeError`. Containers **do not** create unregistered classes themselves.

Therefore, each service, repository or interface you want to inject must be bound in `register()` of a provider.

---

## 2. Create Service Provider

```bash
php ryra gen:provider Book --module=book
```

Provider is self-registered into array `providers` in `book.module.php`.

```php
<?php

namespace Ryra\Modules\Book\Providers;

use Ryra\Core\Container\ServiceProvider;
use Ryra\Modules\Book\Repositories\BookRepository;
use Ryra\Modules\Book\Services\BookService;
use Ryra\Modules\Book\Services\BookServiceInterface;

class BookServiceProvider extends ServiceProvider
{
    // Only used to register services into containers
    public function register(): void
    {
        $this->app->singleton(BookRepository::class, BookRepository::class);

        // Callback receives container, used to create object with parameters
        $this->app->singleton(BookServiceInterface::class, fn ($app) => new BookService(
            $app->get(BookRepository::class),
        ));
    }

    // Run after EVERY provider has finished registering, use another provider's service here
    public function boot(): void
    {
        //
    }
}
```

- `register()` of all providers runs first, then `boot()`.
- Provider runs in the correct order declared in `.module.php`.

---

## 3. Types of registration

| Function | Lifecycle | When to use |
|-----|----------|--------------|
| `singleton($id, $callback)` | Create **once** for the entire server life cycle | The service does not hold the request's own data (repository, client, calculation service, ...) |
| `scoped($id, $callback)` | Created once **per request (coroutine)** | Service holds the request's own state (current user, shopping cart, ...) |
| `transient($id, $callback)` | Create **new each time** retrieve | Disposable object, whose state changes |

Each function has an additional version `...If()` (`singletonIf`, `scopedIf`, `transientIf`) to only register when `$id` does not exist.

`$callback` could be:
- **class name**: container called `new $class()` **no parameters passed**
- **closure** `fn ($app) => ...`: self-created object, `$app` is container

> Because the Swoole server runs continuously, **singleton is shared by every request and every user**. Absolutely do not save request data (user, input, ...) into singleton properties. Use `scoped` or `Context` instead.

### Alias

```php
$this->app->singleton('book.service', fn () => new BookService());
$this->app->alias('book.service', BookServiceInterface::class);
// Now both 'book.service' and BookServiceInterface::class point to the same service
```

---

## 4. Get the service and use it

### Inject via constructor (recommended)

Can be used in controllers, and in classes created with `App::make()` or containers:

```php
class BookController
{
    public function __construct(
        protected BookServiceInterface $books,
    ) {}
}
```

### Inject into the property using `#[Inject]`

```php
use Ryra\Core\Container\Inject;
use Ryra\Core\Config\Repository;

class ReportService
{
    #[Inject]
    protected BookServiceInterface $books;   // Get the type of the attribute

    #[Inject('config')]
    protected Repository $config;            // Get the specified id
}
```

`#[Inject]` only works with objects created by containers: services taken from containers, or objects created with `App::make()`.

### Get it directly

```php
use Ryra\Core\App;

$books = App::service(BookServiceInterface::class);
$books = app(BookServiceInterface::class);           // equivalent helper
App::hasService(BookServiceInterface::class);        // Check if registered
```

### Create an object with self-injection

```php
// Create a new object, manually inject the parameters registered in the container
$report = App::make(ReportService::class);

// Pass additional parameters by name
$report = App::make(ReportService::class, ['year' => 2026]);

// Call a method, inject parameters yourself
App::call([ReportService::class, 'export']);
```

---

## 5. Middleware and global provider

In addition to the module provider, you can register a global provider in the file [`ryra`](../../ryra):

```php
->withProviders(static function (ServiceProviderManager $providers): void {
    $providers->register(\App\Providers\AppServiceProvider::class);
})
```

The core provider list is located at [core/providers.php](../providers.php).
