<?php

namespace Ryra\Core\Encrypter;

class Encrypter
{
    /**
     * The encryption key.
     */
    protected string $key;

    /**
     * The previous / legacy encryption keys.
     */
    protected array $previousKeys = [];

    /**
     * The algorithm used for encryption, in lower case.
     */
    protected string $cipher;

    /**
     * The supported cipher algorithms and their properties.
     */
    private static array $supportedCiphers = [
        'aes-128-cbc' => ['size' => 16, 'aead' => false],
        'aes-256-cbc' => ['size' => 32, 'aead' => false],
        'aes-128-gcm' => ['size' => 16, 'aead' => true],
        'aes-256-gcm' => ['size' => 32, 'aead' => true],
    ];

    /**
     * Create a new encrypter instance.
     *
     * @throws \RuntimeException
     */
    public function __construct(#[\SensitiveParameter] string $key, string $cipher = 'aes-128-cbc')
    {
        if (! static::supported($key, $cipher)) {
            throw self::unsupported();
        }

        $this->key = $key;
        $this->cipher = strtolower($cipher);
    }

    /**
     * Determine if the given key and cipher combination is valid.
     */
    public static function supported(#[\SensitiveParameter] string $key, string $cipher): bool
    {
        if (! isset(self::$supportedCiphers[strtolower($cipher)])) {
            return false;
        }

        return mb_strlen($key, '8bit') === self::$supportedCiphers[strtolower($cipher)]['size'];
    }

    /**
     * Create a new encryption key for the given cipher.
     *
     * @throws \RuntimeException
     */
    public static function generateKey(string $cipher): string
    {
        return random_bytes(self::$supportedCiphers[strtolower($cipher)]['size'] ?? throw self::unsupported());
    }

    /**
     * Encrypt the given value; without $serialize it must be a string.
     */
    public function encrypt(#[\SensitiveParameter] mixed $value, bool $serialize = true): string
    {
        $iv = random_bytes(openssl_cipher_iv_length($this->cipher));

        // Cannot fail: the cipher, the key and the IV length are known to be right.
        $value = \openssl_encrypt($serialize ? serialize($value) : $value, $this->cipher, $this->key, 0, $iv, $tag);

        $iv = base64_encode($iv);
        $tag = base64_encode($tag ?? '');

        // AEAD ciphers authenticate the data with their tag.
        $mac = $this->shouldValidateMac() ? $this->hash($iv, $value, $this->key) : '';

        return base64_encode(json_encode(['iv' => $iv, 'value' => $value, 'mac' => $mac, 'tag' => $tag], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Encrypt a string without serialization.
     */
    public function encryptString(#[\SensitiveParameter] string $value): string
    {
        return $this->encrypt($value, false);
    }

    /**
     * Decrypt the given value.
     *
     * @throws DecryptException
     */
    public function decrypt(string $payload, bool $unserialize = true): mixed
    {
        $payload = $this->getJsonPayload($payload);

        $iv = base64_decode($payload['iv']);

        $this->ensureTagIsValid(
            $tag = empty($payload['tag']) ? null : base64_decode($payload['tag'])
        );

        if ($this->shouldValidateMac()) {
            // Every key is checked, so the time taken does not tell which one matched.
            $validKey = null;
            foreach ($this->getAllKeys() as $key) {
                if ($this->validMacForKey($payload, $key) && $validKey === null) {
                    $validKey = $key;
                }
            }

            if ($validKey === null) {
                throw new DecryptException('The MAC is invalid.');
            }

            $decrypted = \openssl_decrypt($payload['value'], $this->cipher, $validKey, 0, $iv);
        } else {
            foreach ($this->getAllKeys() as $key) {
                $decrypted = \openssl_decrypt($payload['value'], $this->cipher, $key, 0, $iv, $tag);

                if ($decrypted !== false) {
                    break;
                }
            }
        }

        if ($decrypted === false) {
            throw new DecryptException('Could not decrypt the data.');
        }

        return $unserialize ? unserialize($decrypted) : $decrypted;
    }

    /**
     * Decrypt the given string without unserialization.
     *
     * @throws DecryptException
     */
    public function decryptString(string $payload): string
    {
        return $this->decrypt($payload, false);
    }

    /**
     * Create a MAC for the given value.
     */
    protected function hash(
        #[\SensitiveParameter] string $iv,
        #[\SensitiveParameter] mixed $value,
        #[\SensitiveParameter] string $key
    ): string
    {
        return hash_hmac('sha256', $iv.$value, $key);
    }

    /**
     * Get the JSON array from the given payload.
     *
     * @throws DecryptException
     */
    protected function getJsonPayload(string $payload): array
    {
        $payload = json_decode(base64_decode($payload), true);

        if (! $this->validPayload($payload)) {
            throw new DecryptException('The payload is invalid.');
        }

        return $payload;
    }

    /**
     * Verify that the encryption payload is valid.
     */
    protected function validPayload(mixed $payload): bool
    {
        if (! is_array($payload)) {
            return false;
        }

        foreach (['iv', 'value', 'mac'] as $item) {
            if (! isset($payload[$item]) || ! is_string($payload[$item])) {
                return false;
            }
        }

        if (isset($payload['tag']) && ! is_string($payload['tag'])) {
            return false;
        }

        return strlen((string) base64_decode($payload['iv'], true)) === openssl_cipher_iv_length($this->cipher);
    }

    /**
     * Determine if the MAC is valid for the given payload and key.
     */
    protected function validMacForKey(#[\SensitiveParameter] array $payload, #[\SensitiveParameter] string $key): bool
    {
        return hash_equals(
            $this->hash($payload['iv'], $payload['value'], $key), $payload['mac']
        );
    }

    /**
     * Ensure the given tag is a valid tag given the selected cipher.
     *
     * @throws DecryptException
     */
    protected function ensureTagIsValid(?string $tag): void
    {
        $aead = self::$supportedCiphers[$this->cipher]['aead'];

        if ($aead && strlen((string) $tag) !== 16) {
            throw new DecryptException('Could not decrypt the data.');
        }

        if (! $aead && is_string($tag)) {
            throw new DecryptException('Unable to use tag because the cipher algorithm does not support AEAD.');
        }
    }

    /**
     * Determine if we should validate the MAC while decrypting.
     */
    protected function shouldValidateMac(): bool
    {
        return ! self::$supportedCiphers[$this->cipher]['aead'];
    }

    /**
     * Determine if the given value appears to be encrypted by this encrypter.
     */
    public static function appearsEncrypted(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            return false;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload)
            && isset($payload['iv'], $payload['value'], $payload['mac']);
    }

    /**
     * Get the encryption key that the encrypter is currently using.
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * Get the current encryption key and all previous encryption keys.
     */
    public function getAllKeys(): array
    {
        return [$this->key, ...$this->previousKeys];
    }

    /**
     * Get the previous encryption keys.
     */
    public function getPreviousKeys(): array
    {
        return $this->previousKeys;
    }

    /**
     * Set the previous / legacy encryption keys that should be utilized if decryption fails.
     *
     * @throws \RuntimeException
     */
    public function previousKeys(#[\SensitiveParameter] array $keys): static
    {
        foreach ($keys as $key) {
            if (! static::supported($key, $this->cipher)) {
                throw self::unsupported();
            }
        }

        $this->previousKeys = $keys;

        return $this;
    }

    private static function unsupported(): \RuntimeException
    {
        $ciphers = implode(', ', array_keys(self::$supportedCiphers));

        return new \RuntimeException("Unsupported cipher or incorrect key length. Supported ciphers are: {$ciphers}.");
    }
}
