# Cache & Redis

## 1. Cache configuration

File [config/cache.php](../../config/cache.php). Select driver using variable `CACHE_STORE`:

| Driver | Where to save | Notes |
|--------|-----------|---------|
| `database` (default) | Table `cache` in DB | The table is **self-created** on first use (MySQL / PostgreSQL / SQLite) |
| `file` | `storage/cache/data/` | Suitable when running a server |
| `redis` | Redis, connection `cache` in `config/database.php` | Fastest, can be used when running multiple servers |

```dotenv
CACHE_STORE=redis
CACHE_PREFIX=myapp-
```

All keys are prefixed with `CACHE_PREFIX` to avoid duplication between applications.

## 2. Use

```php
use Ryra\Core\Cache\Facade\Cache;

Cache::set('stats', $data);                 // Save forever
Cache::set('stats', $data, 3600);           // save 3600 seconds
Cache::set('stats', $data, new \DateInterval('PT10M')); // save 10 minutes

Cache::get('stats');                        // null if not present
Cache::get('stats', []);                    // default value
Cache::has('stats');
Cache::delete('stats');
Cache::clear();                             // clear all caches
```

### `remember`: If you have it, take it. If you don't have it, calculate it and save it

```php
$books = Cache::remember('books.top', 600, function () {
    return Book::query()->orderBy('views', 'desc')->limit(10)->get();
});
```

### Multiple keys at the same time

```php
Cache::setMultiple(['a' => 1, 'b' => 2], 60);
Cache::getMultiple(['a', 'b'], null);       // ['a' => 1, 'b' => 2]
Cache::deleteMultiple(['a', 'b']);
```

### Use a different driver than the default driver

```php
Cache::driver('file')->set('key', 'value', 60);
```

Values are serialized before saving, so arrays and objects can be saved. With objects, the class must be serializable: not contain closures or resources.

---

## 3. Redis

Configuration in [config/database.php](../../config/database.php), section `redis`. There are 4 connections available: `default`, `cache`, `session`, `queue`. Each connection uses a separate DB index.

```dotenv
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_CLIENT=phpredis      # or predis
```

Need to install extension `redis` (when using `phpredis`) or run `composer require predis/predis` (when using `predis`).

```php
use Ryra\Core\Redis\Facade\Redis;

Redis::set('key', 'value');
Redis::setex('otp:0912345678', 300, '123456');   // expires after 300 seconds
Redis::get('key');
Redis::incr('counter');
Redis::del('key');

// Use a connection other than the default connection
Redis::connection('cache')->get('key');
```

Facade `Redis` supports most Redis commands (string, hash, list, set, sorted set, ...). The function name is the same as the command name.

The commands give the same results with `phpredis` and `predis`:

- A missing value is `null`. A command that Redis refuses (wrong type, script error, ...) throws an exception.
- Keys are written and returned **without** the `prefix` of the configuration, also by `keys()` and `scan()`.
- `set()` takes the expiration as seconds or as options: `Redis::set('key', 'value', ['NX', 'EX' => 60])`.

```php
// Start with null; false means that everything has been read
$cursor = null;
while (($keys = Redis::scan($cursor, 'user:*', 100)) !== false) {
    Redis::del(...$keys);
}

// Inside the callback the commands return nothing useful: the values are in the result
[$visits, $name] = Redis::transaction(function ($redis) {
    $redis->incr('visits');
    $redis->get('name');
});
```

Redis does not roll back a transaction: if one command fails, an exception is thrown but the others are applied.

### Connection pool

Connection Redis is taken from **pool**. Each request (coroutine) borrows a connection and **returns it** when the request ends, you don't need to close it yourself. The pool size is set to `REDIS_POOL_MIN` and `REDIS_POOL_MAX`.

### Pub/Sub

The command `subscribe` blocks the connection, so a separate connection must be used:

```php
Redis::subscriber()->subscribe(['channel'], function (string $channel, string $message) {
    // message processing
});
```

`subscribe` runs until the callback throws an exception.
