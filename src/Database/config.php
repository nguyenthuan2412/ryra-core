
<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection
    |--------------------------------------------------------------------------
    |
    | Specify the default database connection used by the framework.
    | This connection will be used unless another connection is
    | explicitly specified.
    |
    */

    'default' => env('DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Supported drivers:
    | - MySQL
    | - PostgreSQL
    | - SQLite
    | - MongoDB
    |
    */

    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 3306),
            'database' => env('DB_DATABASE', 'app'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'prefix' => env('DB_PREFIX', ''),
            'options' => [
                \PDO::ATTR_TIMEOUT => 10,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO\Mysql::ATTR_INIT_COMMAND =>
                    'SET sql_mode=(SELECT REPLACE(@@sql_mode, "ONLY_FULL_GROUP_BY", ""))',
            ],
            'pool' => [
                'min_connections' => (int) env('DB_POOL_MIN', 1),
                'max_connections' => (int) env('DB_POOL_MAX', 15),
                'wait_timeout' => (float) env('DB_POOL_WAIT_TIMEOUT', 3.0),
                'heartbeat' => (float) env('DB_POOL_HEARTBEAT', 60.0),
                'max_idle_time' => (float) env('DB_POOL_MAX_IDLE_TIME', 60.0),
            ],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 5432),
            'database' => env('DB_DATABASE', 'app'),
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'prefix' => env('DB_PREFIX', ''),
            'schema' => env('DB_SCHEMA', 'public'),
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [
                \PDO::ATTR_TIMEOUT => 10,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ],
            'pool' => [
                'min_connections' => (int) env('DB_POOL_MIN', 1),
                'max_connections' => (int) env('DB_POOL_MAX', 15),
                'wait_timeout' => (float) env('DB_POOL_WAIT_TIMEOUT', 3.0),
                'heartbeat' => (float) env('DB_POOL_HEARTBEAT', 60.0),
                'max_idle_time' => (float) env('DB_POOL_MAX_IDLE_TIME', 60.0),
            ],
        ],

        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => env('DB_PREFIX', ''),
            'foreign_key_constraints' => (bool) env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => (int) env('DB_BUSY_TIMEOUT', 5000),
            'journal_mode' => env('DB_JOURNAL_MODE', 'WAL'),
            'synchronous' => env('DB_SYNCHRONOUS', 'NORMAL'),
            'options' => [
                \PDO::ATTR_TIMEOUT => 10,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ],
        ],

        /*
         * MongoDB
         */

        'mongodb' => [
            'driver' => 'mongodb',
            'uri' => env('MONGODB_URI', 'mongodb://127.0.0.1:27017'),
            'database' => env('MONGODB_DATABASE', 'app'),
            'options' => [],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Configuration
    |--------------------------------------------------------------------------
    |
    | Supported clients:
    | - phpredis
    | - predis
    |
    */

    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'prefix' => env('REDIS_PREFIX', ''),
        ],

        /*
         * Default Redis connection.
         */

        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),

            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),

            'database' => (int) env('REDIS_DB', 0),

            'timeout' => (float) env('REDIS_TIMEOUT', 0.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 60.0),

            'persistent' => (bool) env('REDIS_PERSISTENT', false),

            'pool' => [
                'min_connections' => (int) env('REDIS_POOL_MIN', 1),
                'max_connections' => (int) env('REDIS_POOL_MAX', 10),
                'wait_timeout' => (float) env('REDIS_POOL_WAIT_TIMEOUT', 3.0),
                'heartbeat' => (float) env('REDIS_POOL_HEARTBEAT', -1),
                'max_idle_time' => (float) env('REDIS_POOL_MAX_IDLE_TIME', 60.0),
            ],
        ],

        /*
         * Cache connection.
         */

        'cache' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_CACHE_DB', 1),
            'timeout' => (float) env('REDIS_TIMEOUT', 0.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 60.0),
            'persistent' => (bool) env('REDIS_PERSISTENT', false),
        ],

        /*
         * Session connection.
         */

        'session' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_SESSION_DB', 2),
            'timeout' => (float) env('REDIS_TIMEOUT', 0.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 60.0),
            'persistent' => (bool) env('REDIS_PERSISTENT', false),
        ],

        /*
         * Queue connection.
         */

        'queue' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_QUEUE_DB', 3),
            'timeout' => (float) env('REDIS_TIMEOUT', 0.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 60.0),
            'persistent' => (bool) env('REDIS_PERSISTENT', false),
        ],

    ],

];
