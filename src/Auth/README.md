# Component Auth

Authenticate users through many different ways (JWT, API token, HTTP Basic,
session) after the same API. Changing the authentication method is just changing the internal guard configuration
`config/auth.php`, the business code is still called `auth()->user()`.

## Architecture

Following the Manager + Driver model like `core/Cache` and `core/AI`, but separated into two
shaft:

| Concept | Answer questions | Preset |
|---|---|---|
| **Guard** (driver) | How to get authentication information from request? | `jwt`, `bearer`, `basic`, `session` |
| **User provider** | Where to get user data? | `model` |

| Service | Facade | Role |
|---|---|---|
| `auth` | `Auth` | Guard management, custom driver/provider registration |
| `auth.driver` | — | Default guard of current request |

Guard talks through the contract in `core/Auth/Contracts/`, so the business module
depends only on `Guard` and not on the specific driver.

Service `auth` is bound as **scoped** — each coroutine (each request) has one
separate manager, login state does not leak between requests.

## Prepare the model

The model used for authentication must implement `Authenticatable`. Trait with the same name has been installed
There are 4 methods available, only declare more when the password column is not `password`:

```php
use Ryra\Core\Auth\Contracts\Authenticatable as AuthenticatableContract;
use Ryra\Core\Auth\Traits\Authenticatable;
use Ryra\Core\Database\Model\Model;

class Admin extends Model implements AuthenticatableContract
{
    use Authenticatable;

    protected string $table = 'admins';

    // Default is 'password'
    protected string $authPasswordName = 'password';
}
```

Declare model in `config/auth.php`:

```php
'providers' => [
    'admins' => [
        'driver' => 'model',
        'model' => Admin::class,

        // The condition always applies to all validation queries
        'conditions' => ['deleted_at' => null],

        // Password hashing driver, null is the default of config/hashing.php
        'hash' => null,
    ],
],
```

## Use

```php
use Ryra\Core\Auth\Facade\Auth;

Auth::user();          // ?Authenticatable, null if not logged in
Auth::id();            // user identifier
Auth::check();         // Have you logged in yet?
Auth::authenticate();  // returns user, throws error 401 if not logged in

Auth::guard('guide')->user();   // Specify a specific guard
auth('guide')->user();          // helper, equivalent to the line above
auth()->guard('admin')->id();
```

`Auth::authenticate()` throws `AuthenticationException` (successor to `HttpException`
401) so `core/Http/Exception/Handler` automatically renders into JSON `{"message": ...}`
With status 401, there is no need to catch the error manually.

## Driver `jwt`

```php
'guards' => [
    'admin' => [
        'driver' => 'jwt',
        'provider' => 'admins',

        // Claim must match and be embedded when issuing tokens
        'claims' => ['role' => 'admin'],

        // Override this guard specifically, the rest inherits the common 'jwt' block
        'ttl' => 3600,
    ],
],
```

Tokens are read in this order: header `Authorization: Bearer`, then `input_key`
(query/body), then `cookie` — the latter two are off by default.

```php
$jwt = Auth::guard('admin');

$token = $jwt->attempt(['email' => $email, 'password' => $password]);  // null if false
$token = $jwt->login($admin);        // Issue tokens to available users
$token = $jwt->loginUsingId($id);

$jwt->payload();          // ?Ryra\Core\Jwt\Token
$jwt->claim('role');      // Read claim from the token of the current request
$jwt->token();            // Raw token string sent by the client

$newToken = $jwt->refresh();   // Revoke old tokens, issue new tokens
$jwt->logout();               // put the current token on the blacklist
```

`claims` is both a filter condition and issuance data: missing or wrong token
`role` will be considered not logged in, so the two guards `admin` and `guide` are shared.
A signing key still cannot cross-use each other's tokens.

Want to embed additional claims taken from the model (email, name...), for the model implementation
`JwtSubject`:

```php
class Admin extends Model implements AuthenticatableContract, JwtSubject
{
    public function getJwtIdentifier(): string|int
    {
        return (string) $this->getKey();
    }

    public function getJwtCustomClaims(): array
    {
        return ['email' => $this->email, 'name' => $this->name];
    }
}
```

`logout()` and `refresh()` can only revoke tokens when `'blacklist' => true` is enabled
(default off). Blacklist reuses `core/Jwt/Blacklist`, the default driver is
`redis`, changed to `blacklist_driver` (`redis`, `database`, `file`).

## Driver `bearer`

API token stored in a column of the data table — suitable for long-term tokens for
Machine-to-machine integration, does not expire over time like JWT.

```php
'api' => [
    'driver' => 'bearer',
    'provider' => 'admins',
    'storage_key' => 'api_token',  // column to store tokens
    'hash' => true,                // save sha256, only the client keeps the original token
    'length' => 60,
    'header' => 'X-Api-Token',     // Bearer external header
],
```

```php
$plain = Auth::guard('api')->login($admin);  // Issue new tokens, overwrite old tokens
Auth::guard('api')->logout();                // delete saved token
```

## Driver `basic`

```php
'basic' => [
    'driver' => 'basic',
    'provider' => 'admins',
    'username_field' => 'email',
    'realm' => 'OneGuide',
],
```

When not authenticated, `authenticate()` returns 401 with header `WWW-Authenticate: Basic
realm="..."` so that the browser displays the login dialog box.

## Driver `session`

```php
$web = Auth::guard('web');

$web->attempt(['email' => $email, 'password' => $password]);  // bool
$web->once(['email' => $email, 'password' => $password]);     // do not record session
$web->login($user);
$web->loginUsingId($id);
$web->logout();
```

Need middleware `StartSession` to run first. User identifier stored by key
separate for each guard, so the two guard sessions do not overlap each other.

**Remember-me is not supported yet** — the framework does not have a cookie queue mechanism, would like to have one
Must add cookie recording middleware after response.

## Middleware

Middleware in the framework is declared with **class name** so no parameters are passed
okay. Each guard creates a subclass:

```php
namespace Ryra\Modules\Admin\Middlewares;

use Ryra\Core\Auth\Middleware\Authenticate;

class AuthAdmin extends Authenticate
{
    protected ?string $guard = 'admin';
}
```

```php
#[Group(prefix: 'api/admins', middlewares: [AuthAdmin::class])]
class AdminController { }
```

Middleware calls `authenticate()` (throws 401 if not logged in) then `shouldUse()`,
So the following code only needs `auth()->user()` to output the correct guard.

## Add new drivers

```php
// In the module's ServiceProvider
Auth::extend('sso', fn (string $name, UserProvider $provider, array $config, App $app)
    => new SsoDriver($name, $provider, $config));

Auth::provider('ldap', fn (array $config, App $app) => new LdapUserProvider($config));
```

New driver should inherit `AbstractDriver` (already has `user/check/id/validate/
authenticate/setUser`) and only implement `resolveUser()`. Also implement `TokenGuard` or
`StatefulGuard` if there is token issuance / session storage.

## Note

- `AbstractDriver` user cache resolved within request; call
  `forgetUser()` when re-resolution is needed.
- Guard does not distinguish roles itself. If you want to separate permissions by role, use it
  The provider's `claims` (jwt) or `conditions`, or the combination `core/Permission`.
- The token is in the wrong format, has the wrong signature, is expired, or is on the blacklist
  considered "not logged in" (`user()` returns null) rather than throwing an exception — where
  The decision to block or not is `authenticate()`/middleware.
