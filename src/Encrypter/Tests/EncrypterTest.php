<?php

namespace Ryra\Core\Encrypter\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Encrypter\DecryptException;
use Ryra\Core\Encrypter\EncryptionServiceProvider;
use Ryra\Core\Encrypter\Encrypter;
use Ryra\Core\Encrypter\Facade\Encrypter as EncrypterFacade;
use Ryra\Core\Encrypter\MissingAppKeyException;

class EncrypterTest extends TestCase
{
    private mixed $previousApp = null;

    public static function ciphers(): array
    {
        return [
            'aes-128-cbc' => ['aes-128-cbc', 16],
            'aes-256-cbc' => ['aes-256-cbc', 32],
            'aes-128-gcm' => ['aes-128-gcm', 16],
            'aes-256-gcm' => ['aes-256-gcm', 32],
        ];
    }

    private static function key(int $size, string $char = 'k'): string
    {
        return str_repeat($char, $size);
    }

    /**
     * @return array<string, string>
     */
    private static function open(string $payload): array
    {
        return json_decode(base64_decode($payload), true);
    }

    private static function seal(array $payload): string
    {
        return base64_encode(json_encode($payload));
    }

    private function assertRefused(string $message, callable $decrypt): void
    {
        try {
            $decrypt();
            $this->fail("Expected DecryptException: $message");
        } catch (DecryptException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    // ==================== Round trips ====================

    #[DataProvider('ciphers')]
    public function test_values_and_strings_come_back(string $cipher, int $size): void
    {
        $encrypter = new Encrypter(self::key($size), $cipher);

        $this->assertSame(['id' => 7, 'roles' => ['admin']], $encrypter->decrypt($encrypter->encrypt(['id' => 7, 'roles' => ['admin']])));
        $this->assertSame('héllo', $encrypter->decryptString($encrypter->encryptString('héllo')));
        $this->assertSame('', $encrypter->decryptString($encrypter->encryptString('')));
        $this->assertNull($encrypter->decrypt($encrypter->encrypt(null)));
    }

    #[DataProvider('ciphers')]
    public function test_the_same_value_encrypts_differently_every_time(string $cipher, int $size): void
    {
        $encrypter = new Encrypter(self::key($size), $cipher);

        $this->assertNotSame($encrypter->encryptString('x'), $encrypter->encryptString('x'));
    }

    #[DataProvider('ciphers')]
    public function test_the_payload_shape(string $cipher, int $size): void
    {
        $payload = self::open((new Encrypter(self::key($size), $cipher))->encryptString('secret'));

        $this->assertSame(['iv', 'value', 'mac', 'tag'], array_keys($payload));
        $this->assertSame(str_ends_with($cipher, 'gcm') ? 12 : 16, strlen(base64_decode($payload['iv'])));
        $this->assertStringNotContainsString('secret', base64_decode($payload['value']));

        if (str_ends_with($cipher, 'gcm')) {
            $this->assertSame('', $payload['mac']);
            $this->assertSame(16, strlen(base64_decode($payload['tag'])));
        } else {
            $this->assertSame(64, strlen($payload['mac']));
            $this->assertSame('', $payload['tag']);
        }
    }

    public function test_the_cipher_name_is_case_insensitive(): void
    {
        $upper = new Encrypter(self::key(32), 'AES-256-GCM');

        $this->assertSame('x', (new Encrypter(self::key(32), 'aes-256-gcm'))->decryptString($upper->encryptString('x')));
    }

    public function test_the_default_cipher_is_aes_128_cbc(): void
    {
        $encrypter = new Encrypter(self::key(16));

        $this->assertSame('x', (new Encrypter(self::key(16), 'aes-128-cbc'))->decryptString($encrypter->encryptString('x')));
    }

    // ==================== Keys ====================

    public function test_supported_keys_and_ciphers(): void
    {
        $this->assertTrue(Encrypter::supported(self::key(16), 'aes-128-cbc'));
        $this->assertTrue(Encrypter::supported(self::key(32), 'AES-256-GCM'));
        $this->assertFalse(Encrypter::supported(self::key(32), 'aes-128-cbc'));
        $this->assertFalse(Encrypter::supported(self::key(16), 'aes-256-gcm'));
        $this->assertFalse(Encrypter::supported(self::key(32), 'des-ede3-cbc'));
        // The length is in bytes, not characters.
        $this->assertTrue(Encrypter::supported(str_repeat("é", 16), "aes-256-cbc"));
        $this->assertFalse(Encrypter::supported(str_repeat("é", 16), "aes-128-cbc"));
    }

    #[DataProvider('ciphers')]
    public function test_generated_keys_fit_their_cipher(string $cipher, int $size): void
    {
        $key = Encrypter::generateKey($cipher);

        $this->assertSame($size, strlen($key));
        $this->assertNotSame($key, Encrypter::generateKey($cipher));
        $this->assertSame('x', (new Encrypter($key, $cipher))->decryptString((new Encrypter($key, $cipher))->encryptString('x')));
    }

    public function test_no_key_is_generated_for_an_unknown_cipher(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported cipher or incorrect key length. Supported ciphers are: aes-128-cbc, aes-256-cbc, aes-128-gcm, aes-256-gcm.');

        Encrypter::generateKey('des-ede3-cbc');
    }

    public function test_a_wrong_key_length_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported cipher or incorrect key length.');

        new Encrypter('short', 'aes-256-cbc');
    }

    public function test_the_keys_are_exposed(): void
    {
        $encrypter = (new Encrypter(self::key(32, 'n'), 'aes-256-cbc'))->previousKeys([self::key(32, 'o')]);

        $this->assertSame(self::key(32, 'n'), $encrypter->getKey());
        $this->assertSame([self::key(32, 'o')], $encrypter->getPreviousKeys());
        $this->assertSame([self::key(32, 'n'), self::key(32, 'o')], $encrypter->getAllKeys());
    }

    #[DataProvider('ciphers')]
    public function test_values_encrypted_with_a_previous_key_still_decrypt(string $cipher, int $size): void
    {
        $old     = new Encrypter(self::key($size, 'o'), $cipher);
        $current = (new Encrypter(self::key($size, 'n'), $cipher))->previousKeys([self::key($size, 'x'), self::key($size, 'o')]);

        $this->assertSame('old', $current->decryptString($old->encryptString('old')));
        $this->assertSame('new', $current->decryptString($current->encryptString('new')));
        // New values use the current key only.
        $this->assertRefused(
            str_ends_with($cipher, 'gcm') ? 'Could not decrypt the data.' : 'The MAC is invalid.',
            fn () => $old->decryptString($current->encryptString('new')),
        );
    }

    public function test_a_previous_key_of_the_wrong_length_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported cipher or incorrect key length.');

        (new Encrypter(self::key(32), 'aes-256-cbc'))->previousKeys([self::key(16)]);
    }

    // ==================== Refused payloads ====================

    #[DataProvider('ciphers')]
    public function test_another_key_cannot_decrypt(string $cipher, int $size): void
    {
        $payload = (new Encrypter(self::key($size, 'a'), $cipher))->encryptString('x');

        $this->assertRefused(
            str_ends_with($cipher, 'gcm') ? 'Could not decrypt the data.' : 'The MAC is invalid.',
            fn () => (new Encrypter(self::key($size, 'b'), $cipher))->decryptString($payload),
        );
    }

    #[DataProvider('ciphers')]
    public function test_a_changed_value_is_refused(string $cipher, int $size): void
    {
        $encrypter        = new Encrypter(self::key($size), $cipher);
        $payload          = self::open($encrypter->encryptString('amount=10'));
        $payload['value'] = base64_encode(substr_replace(base64_decode($payload['value']), 'X', 0, 1));

        $this->assertRefused(
            str_ends_with($cipher, 'gcm') ? 'Could not decrypt the data.' : 'The MAC is invalid.',
            fn () => $encrypter->decryptString(self::seal($payload)),
        );
    }

    public function test_a_changed_iv_is_refused(): void
    {
        $encrypter     = new Encrypter(self::key(32), 'aes-256-cbc');
        $payload       = self::open($encrypter->encryptString('x'));
        $payload['iv'] = base64_encode(str_repeat('z', 16));

        $this->assertRefused('The MAC is invalid.', fn () => $encrypter->decryptString(self::seal($payload)));
    }

    public function test_a_changed_gcm_tag_is_refused(): void
    {
        $encrypter      = new Encrypter(self::key(32), 'aes-256-gcm');
        $payload        = self::open($encrypter->encryptString('x'));
        $payload['tag'] = base64_encode(str_repeat("\0", 16));

        $this->assertRefused('Could not decrypt the data.', fn () => $encrypter->decryptString(self::seal($payload)));
    }

    public function test_a_gcm_payload_without_its_tag_is_refused(): void
    {
        $encrypter = new Encrypter(self::key(32), 'aes-256-gcm');
        $payload   = self::open($encrypter->encryptString('x'));

        $payload['tag'] = '';
        $this->assertRefused('Could not decrypt the data.', fn () => $encrypter->decryptString(self::seal($payload)));

        unset($payload['tag']);
        $this->assertRefused('Could not decrypt the data.', fn () => $encrypter->decryptString(self::seal($payload)));

        $payload['tag'] = base64_encode('short');
        $this->assertRefused('Could not decrypt the data.', fn () => $encrypter->decryptString(self::seal($payload)));
    }

    public function test_a_cbc_encrypter_refuses_a_payload_with_a_tag(): void
    {
        $encrypter      = new Encrypter(self::key(32), 'aes-256-cbc');
        $payload        = self::open($encrypter->encryptString('x'));
        $payload['tag'] = base64_encode(str_repeat('t', 16));

        $this->assertRefused(
            'Unable to use tag because the cipher algorithm does not support AEAD.',
            fn () => $encrypter->decryptString(self::seal($payload)),
        );
    }

    public function test_a_payload_of_the_other_cipher_family_is_refused(): void
    {
        $gcm = (new Encrypter(self::key(32), 'aes-256-gcm'))->encryptString('x');
        $cbc = (new Encrypter(self::key(32), 'aes-256-cbc'))->encryptString('x');

        // Their IVs differ in length.
        $this->assertRefused('The payload is invalid.', fn () => (new Encrypter(self::key(32), 'aes-256-cbc'))->decryptString($gcm));
        $this->assertRefused('The payload is invalid.', fn () => (new Encrypter(self::key(32), 'aes-256-gcm'))->decryptString($cbc));
    }

    public function test_a_valid_mac_over_junk_ciphertext_is_refused(): void
    {
        $key       = self::key(32);
        $encrypter = new Encrypter($key, 'aes-256-cbc');
        $iv        = base64_encode(str_repeat('i', 16));
        $value     = base64_encode('not a ciphertext');

        $payload = self::seal(['iv' => $iv, 'value' => $value, 'mac' => hash_hmac('sha256', $iv . $value, $key)]);

        $this->assertRefused('Could not decrypt the data.', fn () => $encrypter->decryptString($payload));
    }

    public static function invalidPayloads(): array
    {
        $iv = base64_encode(str_repeat('i', 16));

        return [
            'not base64 json'  => ['junk'],
            'json scalar'      => [base64_encode('"x"')],
            'missing iv'       => [self::seal(['value' => 'v', 'mac' => 'm'])],
            'missing value'    => [self::seal(['iv' => $iv, 'mac' => 'm'])],
            'missing mac'      => [self::seal(['iv' => $iv, 'value' => 'v'])],
            'value not string' => [self::seal(['iv' => $iv, 'value' => ['v'], 'mac' => 'm'])],
            'tag not string'   => [self::seal(['iv' => $iv, 'value' => 'v', 'mac' => 'm', 'tag' => 5])],
            'short iv'         => [self::seal(['iv' => base64_encode('short'), 'value' => 'v', 'mac' => 'm'])],
            'iv not base64'    => [self::seal(['iv' => '@@@@', 'value' => 'v', 'mac' => 'm'])],
            'iv with junk'     => [self::seal(['iv' => '*' . base64_encode(str_repeat('i', 16)), 'value' => 'v', 'mac' => 'm'])],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_an_invalid_payload_is_refused(string $payload): void
    {
        $this->assertRefused('The payload is invalid.', fn () => (new Encrypter(self::key(32), 'aes-256-cbc'))->decrypt($payload));
    }

    public function test_appears_encrypted(): void
    {
        $encrypter = new Encrypter(self::key(16));

        $this->assertTrue(Encrypter::appearsEncrypted($encrypter->encrypt('x')));
        $this->assertFalse(Encrypter::appearsEncrypted('plain text'));
        $this->assertFalse(Encrypter::appearsEncrypted(base64_encode('{"iv":"a"}')));
        $this->assertFalse(Encrypter::appearsEncrypted(base64_encode('not json')));
        $this->assertFalse(Encrypter::appearsEncrypted(42));
    }

    // ==================== Provider and facade ====================

    private function app(array $config): App
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        $app        = App::getInstance();
        $repository = new Repository();
        $repository->set('app', $config);
        unset($app['config'], $app['encrypter']);
        $app->singleton('config', static fn () => $repository);
        (new EncryptionServiceProvider($app))->register();

        $this->previousApp = $previous;

        return $app;
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
            $this->previousApp = null;
        }
    }

    public function test_the_provider_reads_a_base64_key_and_previous_keys(): void
    {
        $key = random_bytes(32);
        $old = random_bytes(32);
        $app = $this->app(['key' => 'base64:' . base64_encode($key), 'cipher' => 'aes-256-gcm', 'previous_keys' => ['base64:' . base64_encode($old), self::key(32)]]);

        $encrypter = $app->get('encrypter');

        $this->assertSame($key, $encrypter->getKey());
        $this->assertSame([$old, self::key(32)], $encrypter->getPreviousKeys());
        $this->assertSame($encrypter, $app->get('encrypter'));
        $this->assertSame('x', EncrypterFacade::decryptString((new Encrypter($old, 'aes-256-gcm'))->encryptString('x')));
    }

    public function test_the_provider_takes_a_plain_key_without_previous_keys(): void
    {
        $encrypter = $this->app(['key' => self::key(16), 'cipher' => 'aes-128-cbc'])->get('encrypter');

        $this->assertSame(self::key(16), $encrypter->getKey());
        $this->assertSame([], $encrypter->getPreviousKeys());
    }

    public function test_the_provider_needs_a_key(): void
    {
        $app = $this->app(['key' => '', 'cipher' => 'aes-256-cbc']);

        $this->expectException(MissingAppKeyException::class);
        $this->expectExceptionMessage('No application encryption key has been specified.');

        $app->get('encrypter');
    }
}
