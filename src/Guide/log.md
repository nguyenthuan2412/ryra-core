# Ghi log

Ryra uses [Monolog](https://github.com/Seldaek/monolog) to log. By default log is written to `storage/vietiso/logs/vietiso.log`.

## 1. Ghi log

```php
use Ryra\Core\Log\Log;

Log::debug('Temporary value', ['x' => $x]);
Log::info('User created', ['id' => $user->id]);
Log::notice('Configuration is about to expire');
Log::warning('Deprecated method used');
Log::error('Payment failed', ['order' => $orderId, 'exception' => $e]);
Log::critical('Lost database connection');
Log::alert('...');
Log::emergency('...');

// Record exceptions directly
Log::error($e);
```

The second parameter (`context`) is the accompanying data array, written out as JSON at the end of the log line.

## 2. Logger by name/group

```php
$logger = Log::get('payment');              // name 'payment', configuration group 'default'
$logger->info('Callback received', $payload);

$logger = Log::get('payment', 'payment');   // use the 'payment' configuration group
```

The logger name appears in each log line, helping to filter logs by function. Each name + group pair can only be created once and then reused.

## 3. Configuration

File [config/logger.php](../../config/logger.php). Each root key is a **group**, including the list `handlers` (where to write to) and `processors` (to add information to the log).

For example, add group `payment` to write a separate file, one file per day:

```php
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;

return [
    'default' => [ /*... keep the same ...*/ ],

    'payment' => [
        'handlers' => [
            [
                'class' => RotatingFileHandler::class,
                'constructor' => [
                    'filename' => storage_path(join_paths('vietiso', 'logs', 'payment.log')),
                    'maxFiles' => 30,
                    'level' => Level::Info,
                ],
            ],
        ],
        'processors' => [],
    ],
];
```

`constructor` are the parameters passed into the handler's constructor, named after **parameter name**. You can declare additional `formatter` for each handler, like the `default` group.

## 4. Remember

- Uncaught errors in requests are automatically logged by `HandleException`.
- Do not record passwords, tokens or card numbers in the log.
- The Swoole server's own log is located separately at `storage/vietiso/logs/swoole.log`.
