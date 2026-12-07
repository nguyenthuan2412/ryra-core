<?php

namespace Ryra\Core\Encrypter;

use Ryra\Core\Container\ServiceProvider;
use Ryra\Core\Support\Str;

class EncryptionServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton('encrypter', function ($app) {
            $config = $app->get('config')->get('app');

            return (new Encrypter($this->parseKey($config), $config['cipher']))
                ->previousKeys(array_map(
                    fn ($key) => $this->parseKey(['key' => $key]),
                    $config['previous_keys'] ?? []
                ));
        });
    }

    /**
     * Parse the encryption key.
     *
     * @param  array  $config
     * @return string
     */
    protected function parseKey(array $config)
    {
        if (Str::startsWith($key = $this->key($config), $prefix = 'base64:')) {
            $key = base64_decode(Str::after($key, $prefix));
        }

        return $key;
    }

    /**
     * Extract the encryption key from the given configuration.
     *
     * @throws MissingAppKeyException
     */
    protected function key(array $config): string
    {
        if (!empty($config['key'])) {
            return $config['key'];
        }

        throw new MissingAppKeyException;
    }
}