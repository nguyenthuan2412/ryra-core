# Create Controller

## Overview

Controller receives HTTP request and returns response. In Ryra, the controller uses **PHP 8 attributes** to declare routes, middleware, and descriptive information. Thanks to that, the route is declared right next to the processing code, no need for a separate route file.

Quickly create a controller with the command:

```bash
php ryra gen:controller User --module=user
```

Command to create file `modules/user/src/Controllers/UserController.php` (default prefix `api/users`) and register itself to `user.module.php`.

---

## 1. `#[Group]`: route group for the entire class

Place on controller class. Declare a common prefix and common middleware for all routes in the controller.

```php
use Ryra\Core\Route\Attributes\Group;

#[Group(
    prefix: 'api/resource',
    name: 'resource',
    description: 'Resource management endpoints',
    deprecated: false,
    middlewares: [AuthMiddleware::class],
    excludedMiddlewares: [LogMiddleware::class]
)]
class SomeController
{
    // ...
}
```

### Parameter

| Parameters | Type | Default | Description |
|-----------|------|---------|-------------|
| `prefix` | `string` | `''` | The URL prefix is ​​appended to every route in the controller. `/` markers at the beginning and end were excised automatically. |
| `name` | `?string` | `null` | Route group name (optional), used to name routes and generate URLs. |
| `description` | `?string` | `null` | Describes the route group, used when generating API documents. |
| `deprecated` | `bool` | `false` | Mark every route in the group as deprecated in the API documentation. |
| `middlewares` | `array` | `[]` | The middleware list applies to **every** route in the controller. |
| `excludedMiddlewares` | `array` | `[]` | **Ignore** middleware list for routes in the group (useful when wanting to omit a global middleware). |

---

## 2. Attribute according to HTTP method: declare route on each method

The attributes `Get`, `Post`, `Put`, `Delete`, `Patch`, `Head` inherit the same parent class and have the same set of parameters.

### `#[Get]`

```php
use Ryra\Core\Route\Attributes\Get;

#[Get(
    uri: '{id:\d+}',
    name: 'resource.show',
    summary: 'Get resource by ID',
    description: 'Returns the full resource object for the given ID',
    deprecated: false,
    middlewares: [RateLimitMiddleware::class],
    excludedMiddlewares: [],
)]
public function show(int $id): JsonResponse
```

### `#[Post]`

```php
use Ryra\Core\Route\Attributes\Post;

#[Post(
    uri: '/',
    name: 'resource.store',
    summary: 'Create a new resource',
    description: 'Creates a resource from the provided payload',
    middlewares: [ValidationMiddleware::class],
)]
public function store(StoreDTO $dto): JsonResponse
```

### `#[Put]`

```php
use Ryra\Core\Route\Attributes\Put;

#[Put(
    uri: '{id:\d+}',
    name: 'resource.update',
    summary: 'Update an existing resource',
    description: 'Fully replaces the resource with the provided payload',
)]
public function update(int $id, UpdateDTO $dto): JsonResponse
```

### `#[Delete]`

```php
use Ryra\Core\Route\Attributes\Delete;

#[Delete(
    uri: '{id:\d+}',
    name: 'resource.destroy',
    summary: 'Delete a resource',
    description: 'Permanently removes the resource from the system',
)]
public function destroy(int $id): JsonResponse
```

### `#[Patch]`

```php
use Ryra\Core\Route\Attributes\Patch;

#[Patch(
    uri: '{id:\d+}',
    name: 'resource.partial-update',
    summary: 'Partially update a resource',
    description: 'Updates only the provided fields of the resource',
)]
public function partialUpdate(int $id, UpdateDTO $dto): JsonResponse
```

### `#[Head]`

```php
use Ryra\Core\Route\Attributes\Head;

#[Head(
    uri: '{id:\d+}',
    name: 'resource.head',
    summary: 'Get response headers for resource',
    description: 'Same as GET but returns only headers, no body'
)]
public function head(int $id): JsonResponse
```

### General parameters (Get, Post, Put, Delete, Patch, Head)

| Parameters | Type | Default | Description |
|-----------|------|---------|-------------|
| `uri` | `string` | *(required)* | Path calculated from group prefix. Supports parameters of the form `{param}` and `{param:regex}`. Use `'/'` or `''` for the prefix path itself. |
| `name` | `?string` | `null` | Route name, used to generate URL from route name. |
| `summary` | `?string` | `null` | Short summary of the endpoint, shown in the API documentation (Swagger/OpenAPI). |
| `description` | `?string` | `null` | A detailed description of the endpoint, shown in the API documentation. |
| `deprecated` | `bool` | `false` | Mark the endpoint as obsolete in the API documentation. |
| `middlewares` | `array` | `[]` | Middleware applies **only** to this route. Included with the group's middleware. |
| `excludedMiddlewares` | `array` | `[]` | Middleware ignored for this route (overriding group or global middleware). |

---

## 3. `#[Route]`: a route that receives multiple HTTP methods

When an endpoint needs to receive **multiple HTTP methods**, use `#[Route]` instead of individual attributes.

```php
use Ryra\Core\Route\Attributes\Route;

#[Route(
    methods: ['GET', 'POST'],
    uri: '{id:\d+}/options',
    name: 'resource.options',
    summary: 'Get or update resource options',
    description: 'GET returns options, POST updates them',
    deprecated: false,
    middlewares: [AuthMiddleware::class],
    excludedMiddlewares: [],
)]
public function options(int $id): JsonResponse
```

### Parameter

| Parameters | Type | Default | Description |
|-----------|------|---------|-------------|
| `methods` | `string\|array` | *(required)* | One or more HTTP methods that the route receives. Can be string `'GET'` or array `['GET', 'POST']`. |
| `uri` | `string` | *(required)* | The path is calculated from the group prefix, the syntax is the same as other attributes. |
| `name` | `?string` | `null` | Route name. |
| `summary` | `?string` | `null` | Short summary for API documentation. |
| `description` | `?string` | `null` | Detailed description for API documentation. |
| `deprecated` | `bool` | `false` | Mark endpoint as obsolete. |
| `middlewares` | `array` | `[]` | Middleware for this route. |
| `excludedMiddlewares` | `array` | `[]` | Middleware ignores this route. |

---

## 4. Full example

```php
<?php

namespace Ryra\Modules\{ModuleName}\Controllers;

use Ryra\Core\Route\Attributes\Group;
use Ryra\Core\Route\Attributes\Get;
use Ryra\Core\Route\Attributes\Post;
use Ryra\Core\Route\Attributes\Put;
use Ryra\Core\Route\Attributes\Delete;
use Ryra\Core\Route\Attributes\Patch;
use Ryra\Core\Route\Attributes\Head;
use Ryra\Core\Route\Attributes\Route;
use Ryra\Core\Http\Response;
use Ryra\Core\Http\JsonResponse;

#[Group(
    prefix: 'api/resources',
    name: 'resources',
    description: 'Resource management',
    middlewares: [AuthMiddleware::class],
    excludedMiddlewares: []
)]
class ResourceController
{
    #[Get(uri: '/', summary: 'List all resources')]
    public function index(SearchDTO $dto): JsonResponse
    {
        return Response::json(['data' => $result]);
    }

    #[Post(uri: '/', summary: 'Create a resource')]
    public function store(StoreDTO $request): JsonResponse
    {
        return Response::json(['message' => 'Created'], 201);
    }

    #[Get(uri: '{id:\d+}', summary: 'Get resource by ID')]
    public function show(int $id): JsonResponse
    {
        return Response::json(['data' => $resource]);
    }

    #[Put(uri: '{id:\d+}', summary: 'Replace resource')]
    public function update(int $id, UpdateDTO $request): JsonResponse
    {
        return Response::json(['message' => 'Updated']);
    }

    #[Delete(uri: '{id:\d+}', summary: 'Delete resource')]
    public function destroy(int $id): JsonResponse
    {
        return Response::json(['message' => 'Deleted']);
    }

    #[Patch(uri: '{id:\d+}', summary: 'Partially update resource')]
    public function partialUpdate(int $id, UpdateDTO $request): JsonResponse
    {
        return Response::json(['message' => 'Patched']);
    }

    #[Head(uri: '{id:\d+}', summary: 'Get resource headers only')]
    public function head(int $id): JsonResponse
    {
        return Response::json(['headers' => $headers]);
    }

    #[Route(methods: ['GET', 'POST'], uri: '{id:\d+}/options', summary: 'Manage resource options')]
    public function options(int $id): JsonResponse
    {
        return Response::json(['options' => $options]);
    }
}
```

---

## 5. Remember

- Declare the route using **PHP 8 attributes**: `#[Get]`, `#[Post]`, `#[Put]`, `#[Delete]`, `#[Patch]`, `#[Head]`, `#[Route]`
- Group the route using `#[Group(prefix: '...', middlewares: [...])]`
- URI supports parameters `{param}` and `{param:regex}` (e.g. `{id:\d+}`)
- Inject service qua constructor
- Return JSON with `Response::json()`, return HTML with `Response::view()`
- DTO declared in the method parameter is automatically validated from the body/query of the request
- Automatically load model from route parameters (eg `Customer $customer` with route `{customer}`)
- Middleware is grouped in the following order: group → method, then filtered by `excludedMiddlewares`
- The information `summary`, `description`, `deprecated` is automatically read to generate Swagger/OpenAPI documents
