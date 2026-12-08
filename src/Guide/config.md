# Configuration, environment variables & helper functions

## 1. File `.env`

Place it in the project root directory. Each line is a variable `KEY=value`. This file **cannot** be committed (already in `.gitignore`).

```dotenv
APP_ENV=local
APP_DEBUG=true
DB_HOST=127.0.0.1
```

Read value using `env()`:

```php
env('APP_DEBUG');            // true (self-switch type)
env('DB_PORT', 3306);        // has default value
```

`env()` automatically converts the strings `true` → `true`, `false` → `false`, `null` → `null` (not case sensitive). Other values ​​remain as strings.

> `env()` should only be called **inside the files of the `config/`** directory. In your application code, use `config()`.

## 2. Configuration file in `config/`

Each file in [config/](../../config/) returns an array. The file name is the original key.

```php
// config/payment.php
return [
    'default' => env('PAYMENT_GATEWAY', 'vnpay'),
    'gateways' => [
        'vnpay' => [
            'tmn_code' => env('VNPAY_TMN_CODE'),
        ],
    ],
];
```

Read with `config()` with dots to drill down into the array:

```php
config('payment.default');                    // 'vnpay'
config('payment.gateways.vnpay.tmn_code');
config('payment.timeout', 30);                // default if not present
config('app.name');
```

Or use `Repository` via container:

```php
use Ryra\Core\Config\Repository;

$config = app('config');          // Repository
$config->get('app.name');
$config->has('payment.default');
$config->set('payment.default', 'momo');
```

> `config` is a singleton used for all requests. Calling `set()` while processing a request will change the configuration of **all** other requests. `set()` should only be in the provider's `register()` / `boot()`.

## 3. Running environment

```php
use Ryra\Core\App;

App::environment();                       // 'local', 'production', ...
App::environment('local');                // true/false
App::environment(['local', 'staging']);   // true if one of the values matches
App::isProduction();
App::isLocal();
App::isStaging();
```

## 4. Global helper functions

| Function | Description |
|-----|-------|
| `env($key, $default)` | Read environment variables |
| `config($key, $default)` | Read configuration |
| `app($id = null)` | Get the container, or a service by id |
| `base_path($path)` | Absolute path from the project root directory |
| `storage_path($path)` | Path in folder `storage/` |
| `public_path($path)` | Path in the root directory of the default disk (default is `storage/public/`) |
| `join_paths(...$paths)` | Connect path segments using the operating system separator |
| `now()` | Current time (`Date`, Carbon legacy) |
| `collect($items)` | Create `Collection` (see [collection.md](collection.md)) |
| `str($string)` | Create `Stringable` to handle the serial string |
| `route($name, $params)` | Generate URL from route name (see [url.md](url.md)) |
| `url($path, $query)` | Generate absolute URL |
| `t($key, $params)` | Language translation (see [translation.md](translation.md)) |
| `auth($guard)` | Get auth manager / guard (see [core/Auth/README.md](../Auth/README.md)) |
| `asset($path, $module)` | URL to module static file |
| `dump(...)` / `dd(...)` | Print value for debugging (`dd` stops processing request) |
