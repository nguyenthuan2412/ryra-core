<?php

namespace Ryra\Core\Snowflake;

use Ryra\Core\Container\ServiceProvider;

/**
 * config/snowflake.php:
 *
 *     'datacenter'       => 0,        // 0-31, one per server: the worker id is the Swoole worker's
 *     'start_time_stamp' => null,     // seconds; null: 2019-08-08 08:08:08 UTC
 *     'resolver'         => 'memory', // 'memory', 'redis' or a SequenceResolver class
 *     'redis'            => ['connection' => null, 'prefix' => 'snowflake:'],
 */
class SnowflakeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('snowflake', function ($app) {
            $config = (array) $app->get('config')->get('snowflake', []);

            // Read in each process: the generator may be made before Swoole forks its workers.
            $snowflake = new Snowflake((int) ($config['datacenter'] ?? 0), static fn () => self::swooleWorkerId($app));

            if (isset($config['start_time_stamp'])) {
                $snowflake->setStartTimeStamp((int) $config['start_time_stamp'] * 1000);
            }

            $resolver = $config['resolver'] ?? 'memory';

            if ($resolver === 'redis') {
                $redis = (array) ($config['redis'] ?? []);
                $snowflake->setSequenceResolver(new RedisSequenceResolver(
                    $app->get('redis'),
                    $redis['connection'] ?? null,
                    $redis['prefix'] ?? 'snowflake:',
                ));
            } elseif ($resolver !== 'memory') {
                $snowflake->setSequenceResolver(new $resolver());
            }

            return $snowflake;
        });

        $this->app->alias('snowflake', Snowflake::class);
    }

    /**
     * The Swoole worker id, -1 (random) outside a worker.
     */
    private static function swooleWorkerId($app): int
    {
        $server = $app->has('server') ? $app->get('server') : null;

        return $server === null ? -1 : $server->workerId();
    }
}
