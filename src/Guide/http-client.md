# HTTP Client: calls external API

Facade `Http` uses Swoole's HTTP client coroutine. When waiting for a response, the request **does not block** the server, other requests are still processed normally.

```php
use Ryra\Core\HttpClient\Facade\Http;
```

> This client only runs **inside coroutine**. In controllers, middleware or listeners, this condition is always true. If calling from a console command, wrap the code in `\Swoole\Coroutine\run(function () { ... })`.

---

## 1. Send request

```php
// GET: $params is attached to query string (?page=1&limit=10)
$res = Http::get('https://api.example.com/books', ['page' => 1, 'limit' => 10]);

// POST form (application/x-www-form-urlencoded), is the default
$res = Http::post('https://api.example.com/books', ['title' => 'Cricket']);

// POST as JSON: MUST call asJson()
$res = Http::asJson()->post('https://api.example.com/books', ['title' => 'Cricket']);

Http::asJson()->put($url, $data);
Http::asJson()->patch($url, $data);
Http::delete($url);
Http::head($url);
```

> Each call to `Http::...` will create a new client, so configurations such as headers or tokens are not mixed between calls.

## 2. Read response

```php
$res->status();                // 200
$res->ok();                    // status == 200
$res->successful();            // 2xx
$res->failed();                // 4xx or 5xx
$res->clientError();           // 4xx
$res->serverError();           // 5xx
$res->notFound();              // 404 (also unauthorized(), forbidden(), tooManyRequests(), ...)

$res->body();                  // original body string
$res->json();                  // array (json_decode)
$res->json('data.items');      // get by dot
$res->json('data.total', 0);   // with default value
$res->object();                // stdClass
$res->collect('data.items');   // Collection
$res['data'];                  // Accessed as array, equivalent to json('data')

$res->header('Content-Type');
$res->headers();
```

### Throw exception on error

```php
use Ryra\Core\HttpClient\Exception\RequestException;

$data = Http::get($url)->throw()->json();            // 4xx/5xx throws RequestException
$data = Http::get($url)->throwIf($strict)->json();
```

## 3. Header, authentication, timeout

```php
Http::withHeaders(['X-Tenant' => 'abc'])
    ->withHeader('X-Request-Id', $id)
    ->withToken($token)                 // Authorization: Bearer <token>
    ->withBasicAuth('user', 'pass')
    ->withApiKey($key)
    ->acceptJson()                      // Accept: application/json
    ->timeout(10)                       // Maximum total time (seconds)
    ->connectTimeout(3)                 // Maximum connection time (seconds)
    ->get($url);
```

### Base URL

```php
$client = Http::baseUrl('https://api.example.com/v1')->withToken($token);

$client->get('/books');        // https://api.example.com/v1/books
$client->get('/authors');
```

### Add query for every method

```php
Http::withParams(['lang' => 'vi'])->asJson()->post('/search', ['q' => 'php']);
// POST /search?lang=vi, body JSON {"q":"php"}
```

## 4. Upload file

```php
Http::attach('avatar', '/path/to/photo.jpg', 'image/jpeg', 'photo.jpg')
    ->post('https://api.example.com/upload', ['user_id' => 1]);
```

`attach()` automatically transfers the request to `multipart/form-data`. The file must exist on disk, otherwise `RuntimeException` will be thrown.

## 5. Try again on error

```php
Http::retry(3, 500)->get($url);
// Send up to 3 times (including the first time), each time 500ms apart.
// Only retry if response fails (4xx/5xx).
```

## 6. Redirect

By default, the client **does not** follow the redirect itself. Want to enable:

```php
Http::allowRedirect()->get($url);              // Maximum 5 redirects
Http::allowRedirect(max: 10)->get($url);

// Call callback every time you are redirected (automatically enable allowRedirect if not enabled)
Http::onRedirect(function (\Ryra\Core\HttpClient\Response $response, string $location) {
    Log::info("Redirect {$response->status()} -> $location");
})->get($url);
```

## 7. Stream: receive data in parts

Used for Server-Sent Events (eg AI API that returns tokens continuously) or downloading large files without keeping the whole thing in memory:

```php
Http::withToken($key)->asJson()->stream(
    'https://api.example.com/stream',
    function (string $chunk) {
        // process each piece of data
    },
    ['prompt' => 'Hello'],
    'POST',
);
```

- When streaming and not manually setting `timeout()`, the time limit is removed.
- Stream requests **do not** retry.

## 8. HTTP/2

```php
Http::withVersion(2.0)->get($url);   // supports 1.0, 1.1, 2.0
```
