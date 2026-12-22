<?php

namespace Ryra\Core\Encrypter\Facade;

use Ryra\Core\Support\Facade;

/**
 * @method static bool supported(string $key, string $cipher)
 * @method static string generateKey(string $cipher)
 * @method static string encrypt(mixed $value, bool $serialize = true)
 * @method static string encryptString(string $value)
 * @method static mixed decrypt(string $payload, bool $unserialize = true)
 * @method static string decryptString(string $payload)
 * @method static bool appearsEncrypted(mixed $value)
 * @method static string getKey()
 * @method static array getAllKeys()
 * @method static array getPreviousKeys()
 * @method static \Ryra\Core\Encrypter\Encrypter previousKeys(array $keys)
 *
 * @see \Ryra\Core\Encrypter\Encrypter
 */
class Encrypter extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'encrypter';
    }
}