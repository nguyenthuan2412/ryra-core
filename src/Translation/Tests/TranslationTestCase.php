<?php

namespace Ryra\Core\Translation\Tests;

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Translation\Loader\ArrayLoader;
use Ryra\Core\Translation\MessageSelector;
use Ryra\Core\Translation\TranslationServiceProvider;
use Ryra\Core\Translation\Translator;

/**
 * Gives every test its own App instance and its own temporary "lang" folder.
 *
 * Tests in the "known-bug" group describe the correct behaviour of something
 * that is still broken. Leave them out with: --exclude-group known-bug
 */
abstract class TranslationTestCase extends TestCase
{
    protected App $app;

    protected string $root;

    protected string $lang;

    private mixed $previousApp;

    protected function setUp(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);

        $this->app = App::getInstance();
        $this->root = sys_get_temp_dir().'/ryra-translation-'.bin2hex(random_bytes(6));
        $this->lang = $this->root.'/lang';
        mkdir($this->lang, 0777, true);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
        $this->removeFolder($this->root);
    }

    /** Register the module the way an application does. */
    protected function boot(array $config = []): void
    {
        $repository = new Repository();
        $repository->set('translation', $config + [
            'driver' => 'array',
            'locale' => 'vi',
            'fallback' => 'en',
            'available_locales' => ['vi', 'en'],
            'paths' => [$this->lang],
        ]);

        $this->app->singleton('config', static fn () => $repository);
        (new TranslationServiceProvider($this->app))->register();
    }

    /** Write a file relative to the temporary folder. */
    protected function write(string $file, string $content): string
    {
        $path = $this->root.'/'.$file;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $content);

        return $path;
    }

    protected function writePhp(string $file, mixed $data): string
    {
        return $this->write($file, '<?php return '.var_export($data, true).';');
    }

    protected function fileTranslator(string $locale = 'vi', string $fallback = 'en'): Translator
    {
        $loader = new ArrayLoader();
        $loader->addPath($this->lang);

        return new Translator($loader, new MessageSelector(), $locale, $fallback);
    }

    protected function memoryCache(): CacheInterface
    {
        return new class implements CacheInterface {
            public array $items = [];

            public array $ttls = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->items[$key] ?? $default;
            }

            public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
            {
                $this->items[$key] = $value;
                $this->ttls[$key] = $ttl;

                return true;
            }

            public function delete(string $key): bool
            {
                unset($this->items[$key]);

                return true;
            }

            public function clear(): bool
            {
                $this->items = [];

                return true;
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                foreach ($keys as $key) {
                    yield $key => $this->get($key, $default);
                }
            }

            public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
            {
                foreach ($values as $key => $value) {
                    $this->set($key, $value, $ttl);
                }

                return true;
            }

            public function deleteMultiple(iterable $keys): bool
            {
                foreach ($keys as $key) {
                    $this->delete($key);
                }

                return true;
            }

            public function has(string $key): bool
            {
                return isset($this->items[$key]);
            }
        };
    }

    private function removeFolder(string $folder): void
    {
        foreach (array_diff(scandir($folder), ['.', '..']) as $entry) {
            $path = $folder.'/'.$entry;
            is_dir($path) ? $this->removeFolder($path) : unlink($path);
        }

        rmdir($folder);
    }
}
