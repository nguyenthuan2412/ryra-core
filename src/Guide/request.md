# Request: how to use in Controller

## Overview

[`Request`](../Http/Request.php) is the main class to retrieve data from HTTP requests in Ryra. It wraps Swoole's original request and provides convenient functions to read:

- **Query parameters** (`?key=value`)
- **Body data** (JSON, form-data, x-www-form-urlencoded)
- **Headers**
- **Cookies**
- **File upload**
- **Server variable**
- **Session**

Just declare a parameter of type `Request` in the controller method, the framework will automatically inject it.

---

## 1. Inject Request into Controller

### 1.1. Basic way

Declare [`Request`](../Http/Request.php) as a parameter of the method, the framework passes it in itself:

```php
use Ryra\Core\Http\Request;
use Ryra\Core\Http\JsonResponse;
use Ryra\Core\Http\Response;
use Ryra\Core\Route\Attributes\Get;
use Ryra\Core\Route\Attributes\Group;
use Ryra\Core\Route\Attributes\Post;

#[Group(prefix: 'api/books')]
class BookController
{
    #[Get(uri: '/', summary: 'List books')]
    public function index(Request $request): JsonResponse
    {
        // $request is ready to use
        $keyword = $request->input('keyword', '');
        $page    = $request->integer('page', 1);

        return Response::json([...]);
    }
}
```

### 1.2. Combined with route parameter

Request can be used with route parameters:

```php
#[Put(uri: '{id:\d+}', summary: 'Update book')]
public function update(int $id, Request $request): JsonResponse
{
    $title = $request->input('title');
    // ...
}
```

### 1.3. Combined with DTO (validate)

When using DTO, you can still inject additional Requests if you need to read data that is not in the DTO:

```php
#[Post(uri: '/', summary: 'Create book')]
public function store(CreateBookDTO $dto, Request $request): JsonResponse
{
    // $dto contains validated data
    // $request is used to retrieve additional data
    $ip = $request->ip();
    // ...
}
```

---

## 2. Read input data

### 2.1. `input()`: take any value (query + body)

Search in body first, if not then search in query string:

```php
$name    = $request->input('name');          // 'John' or null
$name    = $request->input('name', 'Guest'); // 'John' or 'Guest' (default)
$nested  = $request->input('user.address.city'); // Use dots to get nested data
```

### 2.2. `query()`: only read from query string

```php
$page = $request->query('page');     // ?page=2 → '2'
$sort = $request->query('sort', 'asc');
```

### 2.3. `all()`: entire data (query + body + file)

```php
$data = $request->all();
// [
//     'name' => 'John',
//     'email' => 'john@example.com',
//     'avatar' => UploadedFile,
// ]
```

### 2.4. `has()`: check if key exists

```php
if ($request->has('email')) {
    // have email in request (body, query or file)
}

if ($request->has(['name', 'email'])) {
    // have all the keys
}
```

### 2.5. `__get()`: read as attribute

```php
$name = $request->name; // Equivalent to $request->input('name')
$email = $request->email;
```

---

## 3. Type casting functions

### 3.1. `string()`: returns [`Stringable`](../Support/Str.php)

```php
$name = $request->string('name', '');
// $name is a Stringable object, which can call methods in succession
$slug = $request->string('title')->slug()->lower();
```

### 3.2. `integer()`: forced to int

```php
$age  = $request->integer('age', 0);     // int
$page = $request->integer('page', 1);
```

### 3.3. `float()`: forced to float

```php
$price = $request->float('price', 0.0);
```

### 3.4. `boolean()`: forced to bool

```php
$active = $request->boolean('is_active', false);
// "1", "true", "on", "yes" → true
// "0", "false", "off", "no", "" → false
```

### 3.5. `date()`: read date

```php
use DateTimeInterface;

$startDate = $request->date('start_date');
// Returns DateTimeInterface or null

$customFormat = $request->date('start_date', 'Y-m-d');
// Read according to specific format
```

### 3.6. `enum()`: get Backed Enum from input

```php
use App\Enums\Status;

$status = $request->enum('status', Status::class);
// ?Status: returns enum or null
```

---

## 4. Read headers

### 4.1. `header()`: get header value

```php
$token     = $request->header('Authorization');
$userAgent = $request->header('User-Agent', 'Unknown');
$lang      = $request->header('Accept-Language');
```

### 4.2. `hasHeader()`: check header exists

```php
if ($request->hasHeader('X-Request-Id')) {
    // ...
}
```

### 4.3. `bearerToken()`: get Bearer token

```php
$token = $request->bearerToken();
// Authorization: Bearer abc123 → 'abc123'
// Returns null if not present
```

### 4.4. `userAgent()`: quickly retrieve User-Agent

```php
$ua = $request->userAgent(); // Equivalent to $request->header('User-Agent')
```

### 4.5. `isJson()` / `wantsJson()`: check Content-Type / Accept

```php
if ($request->isJson()) {
    // Content-Type is application/json
}

if ($request->wantsJson()) {
    // Header Accept prioritizes JSON
}
```

### 4.6. `accepts()`: check Accept header

```php
if ($request->accepts('application/json')) {
    // Client accepts JSON
}

if ($request->accepts(['application/json', 'text/html'])) {
    // The client accepts one of the formats
}
```

---

## 5. Cookies

```php
$sessionId = $request->cookie('session_id');
$hasCookie = $request->hasCookie('remember_token');
```

---

## 6. File upload

### 6.1. `file()`: get uploaded file

```php
use Ryra\Core\Http\File\UploadedFile;

$avatar = $request->file('avatar'); // ?UploadedFile

if ($avatar) {
    $originalName = $avatar->getClientOriginalName();
    $extension    = $avatar->getClientOriginalExtension();
    $size         = $avatar->getSize();
    $mime         = $avatar->getMimeType();
    $path         = $avatar->getPathname();
}
```

### 6.2. Check if there is a file or not

```php
if ($request->has('avatar')) {
    // Request has file 'avatar'
}
```

---

## 7. HTTP method & URL

### 7.1. `method()` / `isMethod()`

```php
$method = $request->method(); // 'GET', 'POST', ...

if ($request->isMethod('post')) {
    // It's a POST request
}

if ($request->isMethodSafe()) {
    // GET, HEAD, OPTIONS, TRACE
}

if ($request->isMethodCacheable()) {
    // GET, HEAD
}
```

### 7.2. URL functions

```php
$uri     = $request->uri();          // /api/books?page=1 → '/api/books'
$url     = $request->url();          // https://example.com/api/books
$fullUrl = $request->fullUrl();      // https://example.com/api/books?page=1

// Create a new URL with query parameters
$newUrl  = $request->fullUrlWithQuery(['page' => 2]);
// https://example.com/api/books?page=2

// Check the URL according to the pattern
if ($request->is('api/books/*')) { ... }
if ($request->fullUrlIs('*page=*')) { ... }
```

### 7.3. Schema (HTTP/HTTPS)

```php
$schema = $request->schema(); // 'https' or 'http'
$secure = $request->isSecure();
```

### 7.4. Host & Port

```php
$host = $request->getHost(); // 'example.com'
$port = $request->port();    // 443, 80, ...
```

---

## 8. Client's IP

```php
$ip  = $request->ip();         // '192.168.1.1'
$ips = $request->ips();        // ['192.168.1.1', ...]: IP string when passing through proxy
$ip  = $request->getClientIp();
```

---

## 9. Session

```php
$session = $request->session(); // ?Session

if ($request->hasSession()) {
    $userId = $session->get('user_id');
}
```

---

## 10. Content Negotiation

### 10.1. Language

```php
$languages = $request->getLanguages();
// ['vi', 'en', ...] in order of priority in Accept-Language

$preferred = $request->getPreferredLanguage(['vi', 'en', 'ja']);
// 'vi': best language match in the support list
```

### 10.2. Content type

```php
$types = $request->getAcceptableContentTypes();
// ['application/json', 'text/html', ...]

$format = $request->getRequestFormat(); // 'html' (default)
```

---

## 11. AJAX & PJAX

```php
if ($request->ajax()) {
    // X-Requested-With: XMLHttpRequest
}

if ($request->pjax()) {
    // X-PJAX header
}
```

---

## 12. ETags & Cache

```php
$etags = $request->getETags(); // Taken from the If-None-Match header

if ($request->isNoCache()) {
    // Cache-Control: no-cache or Pragma: no-cache
}
```

---

## 13. Access Swoole's original request

When you need to use Swoole's request object directly:

```php
$swooleRequest = $request->getSwooleRequest();
$fd = $request->fd; // File descriptor (TCP connection)
```

---

## 14. Current route

```php
$route = $request->route(); // ?Route
// Or
$route = $request->getRoute();
```

---

## 15. Full example

```php
<?php

namespace Ryra\Modules\Book\Controllers;

use Ryra\Core\Http\JsonResponse;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\Route\Attributes\Delete;
use Ryra\Core\Route\Attributes\Get;
use Ryra\Core\Route\Attributes\Group;
use Ryra\Core\Route\Attributes\Post;
use Ryra\Core\Route\Attributes\Put;
use Ryra\Modules\Book\DTOs\UpsertBookDTO;
use Ryra\Modules\Book\Models\Book;
use Ryra\Modules\Book\Services\BookServiceInterface;
use Ryra\Modules\Common\Middlewares\AuthMiddleware;

#[Group(
    prefix: 'api/books',
    middlewares: [AuthMiddleware::class],
    description: 'Book management'
)]
class BookController
{
    public function __construct(
        protected BookServiceInterface $bookService,
    ) {}

    #[Get(uri: '/', summary: 'List books')]
    public function index(Request $request): JsonResponse
    {
        // Read query parameters with casting
        $keyword = $request->string('keyword', '');
        $page    = $request->integer('page', 1);
        $perPage = min(50, $request->integer('per_page', 10));
        $status  = $request->enum('status', BookStatus::class);

        // Check if the client wants to receive JSON
        if ($request->wantsJson()) {
            $books = $this->bookService->paginate($keyword, $page, $perPage, $status);
            return Response::json([
                'message' => 'Success',
                ...$books->toArray(),
            ]);
        }

        // If it's not JSON, it returns a format error
        return Response::json(['message' => 'Unsupported format'], 406);
    }

    #[Post(uri: '/', summary: 'Create new book')]
    public function store(UpsertBookDTO $dto, Request $request): JsonResponse
    {
        // DTO has been automatically validated, request is used to get more information
        $createdBy = $request->input('created_by', auth()->id());

        $book = $this->bookService->create($dto, $createdBy);

        return Response::json([
            'message' => 'Book created successfully',
            'data'    => $book,
        ], 201);
    }

    #[Get(uri: '{book:\d+}', summary: 'Book details')]
    public function show(Book $book): JsonResponse
    {
        return Response::json([
            'message' => 'Success',
            'data'    => $book->toArray(),
        ]);
    }

    #[Put(uri: '{book:\d+}', summary: 'Update book')]
    public function update(Book $book, UpsertBookDTO $dto): JsonResponse
    {
        $updated = $this->bookService->update($book->id, $dto);

        return Response::json([
            'message' => 'Book updated successfully',
            'data'    => $updated,
        ]);
    }

    #[Delete(uri: '{book:\d+}', summary: 'Delete book')]
    public function destroy(Book $book): JsonResponse
    {
        $book->delete();

        return Response::json([
            'message' => 'Book deleted successfully',
        ]);
    }

    #[Post(uri: '{book:\d+}/cover', summary: 'Upload cover image')]
    public function uploadCover(Book $book, Request $request): JsonResponse
    {
        // Handling file uploads
        $file = $request->file('cover');

        if (!$file) {
            return Response::json([
                'message' => 'No file uploaded',
            ], 400);
        }

        // Check file type
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($file->getMimeType(), $allowedMimes)) {
            return Response::json([
                'message' => 'Invalid file type. Allowed: JPEG, PNG, WebP',
            ], 422);
        }

        // Upload and save
        $path = $file->move('books/covers'); // save to storage/public/books/covers, returns relative path
        $book->cover_url = $path;
        $book->save();

        return Response::json([
            'message' => 'Cover uploaded successfully',
            'data'    => ['url' => $path],
        ]);
    }

    #[Get(uri: 'stats', summary: 'Book statistics')]
    public function stats(Request $request): JsonResponse
    {
        // Use multiple Request functions in the same action
        $filters = [
            'from'  => $request->date('from'),
            'to'    => $request->date('to'),
            'genre' => $request->input('genre'),
        ];

        // Get statistics
        $stats = $this->bookService->getStats($filters);

        return Response::json([
            'message'    => 'Stats retrieved',
            'data'       => $stats,
            'request_ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
```

---

## 16. Quick comparison table

| Function | Data source | Return type | Notes |
|--------|-------------|-------------|-------|
| `input(key, default)` | Body → Query | `mixed` | Search in body first, if not then search in query |
| `query(key)` | Query string | `mixed` | Only `?key=value` |
| `all()` | Body + Query + Files | `array` | Add all |
| `string(key, default)` | Body → Query | `Stringable` | String object, callable serially |
| `integer(key, default)` | Body → Query | `int` | Compress to int |
| `float(key, default)` | Body → Query | `float` | Force to float |
| `boolean(key, default)` | Body → Query | `bool` | Force to bool |
| `date(key, format?)` | Body → Query | `?DateTimeInterface` | Read the date |
| `enum(key, class)` | Body → Query | `?BackedEnum` | Backed Enum |
| `header(key, default)` | Headers | `mixed` | HTTP headers |
| `bearerToken()` | Authorization header | `?string` | The token part after "Bearer " |
| `cookie(key, default)` | Cookies | `mixed` | Request cookies |
| `file(key)` | File upload | `?UploadedFile` | File upload |
| `has(key)` | Body + Query + Files | `bool` | Check existence |
| `method()` | Server | `string` | HTTP method |
| `uri()` | Server | `string` | URI path |
| `url()` | Server | `string` | Full URL (without query) |
| `fullUrl()` | Server | `string` | Full URL (with query) |
| `ip()` | Server/Proxy | `string` | Client IP |
| `schema()` | Server/Proxy | `string` | `https` or `http` |
| `isSecure()` | Server/Proxy | `bool` | Do you use SSL/TLS? |
| `ajax()` | Headers | `bool` | Is it XMLHttpRequest? |
| `wantsJson()` | Accept header | `bool` | Client wants to receive JSON? |
| `isJson()` | Content-Type | `bool` | The body of the request is JSON? |
| `session()` | Session | `?Session` | Session instance |
| `route()` | Route | `?Route` | Current Route |
