# Create Middleware

## Generate middleware by command

You can quickly create a middleware class with the available command:

```bash
php ryra gen:middleware --module=user EnsureTokenIsValid
```

This command creates file `modules/user/src/Middlewares/EnsureTokenIsValidMiddleware.php` (class `EnsureTokenIsValidMiddleware`) with basic structure, you only need to write logic.

Command options:

| Options | Description |
|----------|-------|
| `--module` | Module contains middleware (required) |
| `-f` / `--force` | Overwrite if file already exists |

The command always adds the suffix `Middleware` to the class name. If you have already typed the suffix, the command will not be added again, so `EnsureTokenIsValid` and `EnsureTokenIsValidMiddleware` both create the same file.

> Middleware created with the command **does not** register itself anywhere. You attach it yourself in one of four ways in the "How to use" section.

## Basic structure

```php
<?php

namespace Ryra\Modules\{ModuleName}\Middlewares;

use Closure;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;

class EnsureTokenIsValidMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        // Processing before entering the controller
        // e.g. check permissions, edit request,...

        // Move on to the next middleware / controller
        $response = $next($request);

        // Processed after the controller has finished running
        // For example: edit response, add header, ...

        return $response;
    }
}
```

## How to use

Middleware can be registered at **four levels**, depending on the scope you want to apply:

### 1. Global — file `ryra`

Register in the main executable file [`ryra`](../../ryra) via `withMiddleware()` to apply to **all requests** of the application:

```php
// ryra
->withMiddleware(static function (MiddlewareCollection $middlewares): void {
    $middlewares->use([
        HandleCors::class,
        HandleException::class,
        TrimStrings::class,
        ConvertEmptyStringsToNull::class,
        EnsureTokenIsValidMiddleware::class,
    ]);
})
```

### 2. Full module — file `.module.php`

Add the key `middlewares` to the module's `.module.php` file to apply to **all routes** in that module:

```php
// modules/user/user.module.php
return [
    'name' => 'User Management',

    'controllers' => [
        UserController::class,
    ],

    'providers' => [
        UserServiceProvider::class,
    ],

    'middlewares' => [
        EnsureTokenIsValidMiddleware::class,
    ],
];
```

The module manager reads this key and registers each middleware for the module via [`MiddlewareServiceProvider`](../Middleware/MiddlewareServiceProvider.php#L22).

### 3. Route group — attribute `#[Group]`

Attach middleware to the entire route group using the attribute [`#[Group]`](../Route/Attributes/Group.php#L12) placed on the controller class:

```php
use Ryra\Core\Route\Attributes\Group;

#[Group(prefix: 'api/admin', middlewares: [AuthMiddleware::class, EnsureTokenIsValidMiddleware::class])]
class AdminController
{
    // ...
}
```

### 4. A route — attribute `#[Route]`

Attach middleware to a specific route using the attribute [`#[Route]`](../Route/Attributes/Route.php#L12) (or `#[Get]`, `#[Post]`, ...) placed on the controller method:

```php
use Ryra\Core\Route\Attributes\Route;

#[Route(methods: ['POST'], uri: '/login', middlewares: [EnsureTokenIsValidMiddleware::class])]
public function login(Request $request): Response
{
    // ...
}
```

### Exclude middleware

Both `#[Group]` and `#[Route]` have the `excludedMiddlewares` parameter to remove middleware at a more granular level:

```php
#[Group(prefix: 'api/admin', middlewares: [AuthMiddleware::class, LogRequest::class], excludedMiddlewares: [LogRequest::class])]
class PublicController
{
    // ...
}
```

## Order of execution

Middleware runs in the following order (outer layer runs first):

1. **Global**: register in `ryra` via `withMiddleware()`
2. **Module**: registered in `.module.php`, key `middlewares`
3. **Group**: register via `#[Group(middlewares: [...])]`
4. **Route**: register via `#[Route(middlewares: [...])]`

Each level passes requests to the next level via `$next($request)`, so **route level middleware runs closest to the controller**.

## Remember

- It is a normal class (no need to implement interface), has method `handle(Request $request, Closure $next)`. See a real example in [core/Middleware/](../Middleware/)
- `$next($request)` transfers processing rights to the next middleware or controller
- You can edit the request before it is sent and edit the response after it is received
- Each level can declare multiple middleware
- Use `excludedMiddlewares` to remove inherited middleware at the group or route level
