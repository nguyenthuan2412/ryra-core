# Response: returns results from Controller

Every method in the controller must return a [`Response`](../Http/Response.php) object (or its subclass). The fastest way is to use `Response`'s static functions.

```php
use Ryra\Core\Http\Response;
use Ryra\Core\Http\JsonResponse;
```

---

## 1. Response types

### JSON

```php
return Response::json(['data' => $users]);                 // 200
return Response::json(['message' => 'Created'], 201);      // with status code
return Response::json($data, 200, ['X-Total' => '100']);   // header included
```

`$data` can be an array, model, collection, `Paginator` or any object that implements `JsonSerializable`.

### HTML from Twig view

```php
return Response::view('welcome.twig', ['title' => 'Home page']);
```

- Paths that **do not** start with `@` will be found in the `views/` directory of the **module containing the current controller**.
- To get the view of another module, use the prefix `@{module}`, for example `Response::view('@user/profile.twig')`.

### HTML/plain text

```php
return Response::html('<h1>Hello</h1>');
return Response::text('OK');
```

### Redirect

```php
return Response::redirect('/login');                 // 302
return Response::redirect('/new-url', 301);          // permanent redirect
return Response::redirect()->withRoute('user.show', ['id' => 1]); // by route name
return Response::redirect()->back();                 // return to previous page (need session)
```

When redirecting, flash data can be included (requires middleware `StartSession`):

```php
return Response::redirect()->back()
    ->with('success', 'Saved')       // flash a value
    ->withErrors(['email' => 'Sai'])  // flash error
    ->withInput();                    // Re-flash the user-entered data
```

### Download files

```php
// Files available on disk
return Response::download(storage_path('public/report.pdf'), 'bao-cao.pdf');

// Content generated at runtime
return Response::streamDownload(fn () => yield $csv, 'export.csv');
```

### Stream (send gradually)

```php
return Response::stream(function () {
    foreach ($rows as $row) {
        yield json_encode($row) . "\n";
    }
}, 200, ['Content-Type' => 'application/x-ndjson']);
```

Callback must be **generator** (use `yield`). Each time `yield`, a piece of data is sent immediately to the client.

---

## 2. Header, cookie, status

The `with*` functions return the response themselves so they can be called serially:

```php
return Response::json($data)
    ->setStatusCode(202)
    ->withHeader('X-Request-Id', $id)
    ->withHeaders(['Cache-Control' => 'no-store'])
    ->withCookie('theme', 'dark', expire: now()->addDays(30))
    ->withoutCookie('old_cookie');
```

Parameter of `withCookie()`: `name, value, expire, path = '/', domain, secure, httpOnly = true, raw = false, sameSite = 'lax', partitioned = false`.

---

## 3. Return HTTP errors with exception

Instead of generating the error response yourself, you can use the `throw` exception available in [`Ryra\Core\Http\Exception`](../Http/Exception/). Middleware `HandleException` will capture and return:

- JSON `{"message": "..."}` if the client sends the header `Accept: application/json`
- HTML error page in the remaining cases

```php
use Ryra\Core\Http\Exception\NotFoundHttpException;
use Ryra\Core\Http\Exception\AccessDeniedHttpException;

if (!$book) {
    throw new NotFoundHttpException('No books found');
}
```

Some commonly used exceptions:

| Exception | Status |
|-----------|--------|
| `BadRequestHttpException` | 400 |
| `UnauthorizedHttpException` | 401 |
| `AccessDeniedHttpException` | 403 |
| `NotFoundHttpException` | 404 |
| `MethodNotAllowedHttpException` | 405 |
| `ConflictHttpException` | 409 |
| `UnprocessableEntityHttpException` | 422 |
| `TooManyRequestsHttpException` | 429 |
| `ServiceUnavailableHttpException` | 503 |

Other Exception (not HTTP exception):
- `APP_DEBUG=true`: displays error details (JSON or HTML page)
- `APP_DEBUG=false`: returns a generic 500 error, details are recorded in the log

## 4. Error validating DTO

When DTO validation fails, the framework returns status **422**:

```json
{
  "message": "...",
  "errors": { "email": ["..."] }
}
```

> Clients calling the API should always send the `Accept: application/json` header. The DTO error above is always JSON; to send a form back to the previous page, override `failedValidation()` and return `Response::redirect()->back()->withErrors($th->getErrors())->withInput()`.

To change the error format for a DTO, override the static function `failedValidation()`:

```php
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\ValidatedDTO\ValidationException;

class StoreBookDTO extends ValidatedDTO
{
    public static function failedValidation(Request $request, ValidationException $th): Response
    {
        return Response::json([
            'success' => false,
            'errors' => $th->getErrors(),
        ], 422);
    }
}
```
