# Session

Sessions store individual user data between requests, such as web login information, shopping carts, or flash notifications. APIs that use tokens (JWT) usually do not require sessions.

## 1. Turn on sessions

Sessions are **not** enabled by default. You need to add middleware `StartSession` for routes that want to use sessions:

```php
use Ryra\Core\Session\Middleware\StartSession;

// For all modules: modules/web/web.module.php
'middlewares' => [
    StartSession::class,
],

// Or for a controller
#[Group(prefix: 'account', middlewares: [StartSession::class])]
class AccountController { /* ... */ }
```

This middleware reads the session from the cookie when the request comes in, then saves it automatically when the request ends.

If you need to inject validation errors into the Twig view under the variable `errors`, add middleware `Ryra\Core\Twig\Middleware\ShareErrorsFromSession` **after** `StartSession`.

## 2. Configuration

File [config/session.php](../../config/session.php):

```dotenv
SESSION_DRIVER=file          # file | database | null
SESSION_LIFETIME=120         # number of minutes
SESSION_COOKIE=ryra_session
SESSION_SECURE_COOKIE=true   # enabled when running HTTPS
SESSION_SAME_SITE=lax
```

| Driver | Where to save |
|--------|-----------|
| `file` | `storage/vietiso/sessions/` |
| `database` | Table `sessions` (changed to `SESSION_TABLE`) |
| `null` | Do not save (used when testing) |

When running multiple servers behind a load balancer, use `database`.

Driver `database` **does not** create the table itself. You need to create first:

```sql
CREATE TABLE sessions (
    id            VARCHAR(255) PRIMARY KEY,
    user_id       BIGINT NULL,
    ip_address    VARCHAR(45) NULL,
    user_agent    TEXT NULL,
    payload       LONGTEXT NOT NULL,
    last_activity INT NOT NULL,
    INDEX (last_activity)
);
```

## 3. Use

```php
use Ryra\Core\Session\Facade\Session;

Session::put('cart', ['book-1' => 2]);
Session::get('cart', []);              // with default value
Session::has('cart');
Session::pull('cart');                 // take it out and delete it
Session::forget('cart');
Session::push('viewed', $bookId);      // add to array
Session::increment('visits');
Session::flush();                      // delete all

Session::regenerateToken();            // exchange CSRF token, should be called after logging in
Session::id();
```

Or get it from request:

```php
public function index(Request $request): Response
{
    if ($request->hasSession()) {
        $userId = $request->session()->get('user_id');
    }
}
```

## 4. Flash: data is only used for the next request

```php
// Often used when redirecting
return Response::redirect()->back()
    ->with('success', 'Saved successfully');

// In the next request
Session::get('success');
```

Retrieve entered user data after error validation:

```php
return Response::redirect()->back()->withErrors($errors)->withInput();

// Request sau
$request->session()->getOldInput('email');
$request->session()->getErrors();
```

In Twig, use the `old('email')` function to fill in the form again.

## 5. Remember

- `StartSession` must be present for `Session::...` and `Response::redirect()->back()` to work.
- Each request has its own session object, so data is not mixed between users.
