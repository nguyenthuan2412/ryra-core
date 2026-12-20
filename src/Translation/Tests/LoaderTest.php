<?php

namespace Ryra\Core\Translation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ryra\Core\Contracts\Translation\Loader;
use Ryra\Core\Translation\Exceptions\TranslationException;
use Ryra\Core\Translation\Loader\AbstractLoader;
use Ryra\Core\Translation\Loader\ArrayLoader;
use Ryra\Core\Translation\Loader\CachedLoader;
use Ryra\Core\Translation\Loader\JsonLoader;

class LoaderTest extends TranslationTestCase
{
    public static function fileLoaders(): array
    {
        return [
            'php' => [ArrayLoader::class, 'php', static fn (array $data): string => '<?php return '.var_export($data, true).';'],
            'json' => [JsonLoader::class, 'json', static fn (array $data): string => json_encode($data)],
        ];
    }

    #[DataProvider('fileLoaders')]
    public function test_load(string $class, string $extension, \Closure $encode): void
    {
        $this->write("lang/en/app.$extension", $encode(['a' => 'A', 'deep' => ['b' => 'B']]));
        $loader = new $class();

        $this->assertSame([], $loader->load('en', 'app'), 'no path yet');

        $loader = new $class();
        $loader->addPath($this->lang.'/');
        $this->assertSame(['a' => 'A', 'deep' => ['b' => 'B']], $loader->load('en', 'app'));
        $this->assertSame([], $loader->load('vi', 'app'));
        $this->assertSame([], $loader->load('en', 'nope'));
    }

    #[DataProvider('fileLoaders')]
    public function test_later_paths_override_earlier_ones(string $class, string $extension, \Closure $encode): void
    {
        $this->write("lang/en/app.$extension", $encode(['a' => 'A', 'deep' => ['b' => 'B', 'c' => 'C']]));
        $this->write("more/en/app.$extension", $encode(['deep' => ['b' => 'changed'], 'd' => 'D']));
        $loader = new $class();
        $loader->addPath($this->lang);
        $loader->addPath($this->root.'/more');

        $this->assertSame(['a' => 'A', 'deep' => ['b' => 'changed', 'c' => 'C'], 'd' => 'D'], $loader->load('en', 'app'));
    }

    #[DataProvider('fileLoaders')]
    public function test_a_path_for_one_group_replaces_the_general_paths(string $class, string $extension, \Closure $encode): void
    {
        $this->write("lang/en/app.$extension", $encode(['a' => 'general']));
        $this->write("lang/en/other.$extension", $encode(['a' => 'other']));
        $this->write("own/en/app.$extension", $encode(['a' => 'own']));
        $loader = new $class();
        $loader->addPath($this->lang);
        $loader->addPath($this->root.'/own', 'app');

        $this->assertSame(['a' => 'own'], $loader->load('en', 'app'));
        $this->assertSame(['a' => 'other'], $loader->load('en', 'other'));
    }

    #[DataProvider('fileLoaders')]
    public function test_namespaces(string $class, string $extension, \Closure $encode): void
    {
        foreach (['lang/en/app', 'lang/en/auth', 'more/en/app', 'lang/vi/only_vi'] as $file) {
            $this->write("$file.$extension", $encode(['x' => 'X']));
        }
        $this->write('lang/en/notes.txt', 'ignored');
        $loader = new $class();
        $loader->addPath($this->lang);
        $loader->addPath($this->root.'/more');

        $this->assertSame(['app', 'auth'], array_values($loader->namespaces('en')));
        $this->assertSame([], $loader->namespaces('ja'));
    }

    #[DataProvider('fileLoaders')]
    public function test_clear_cache(string $class, string $extension, \Closure $encode): void
    {
        $loader = new $class();
        $loader->addPath($this->lang);
        $write = fn (string $value) => $this->write("lang/en/app.$extension", $encode(['v' => $value]));
        $isLoaded = new \ReflectionMethod(AbstractLoader::class, 'isLoaded');

        $write('1');
        $this->assertFalse($isLoaded->invoke($loader, 'en', 'app'));
        $this->assertSame(['v' => '1'], $loader->load('en', 'app'));
        $this->assertTrue($isLoaded->invoke($loader, 'en', 'app'));

        $write('2');
        $this->assertSame(['v' => '1'], $loader->load('en', 'app'), 'kept in memory');

        foreach ([[['vi'], '1'], [['en', 'other'], '1'], [['en', 'app'], '2'], [['en'], '3'], [[], '4']] as [$arguments, $expected]) {
            $loader->clearCache(...$arguments);
            $this->assertSame(['v' => $expected], $loader->load('en', 'app'));
            $write((string) ((int) $expected + 1));
        }
    }

    public function test_a_php_file_must_return_an_array(): void
    {
        $file = $this->writePhp('lang/en/bad.php', 'text');
        $loader = new ArrayLoader();
        $loader->addPath($this->lang);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage("Invalid translation file: $file - PHP translation file must return an array");
        $loader->load('en', 'bad');
    }

    public function test_invalid_json(): void
    {
        $loader = new JsonLoader();
        $loader->addPath($this->lang);

        foreach (['{bad' => 'Invalid JSON in translation file', '' => 'Invalid JSON in translation file', '"text"' => 'JSON must decode to an array', 'null' => 'JSON must decode to an array'] as $content => $message) {
            $this->write('lang/en/bad.json', $content);

            try {
                $loader->load('en', 'bad');
                $this->fail("accepted [$content]");
            } catch (TranslationException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertStringContainsString('bad.json', $e->getMessage());
            }
        }
    }

    public function test_an_unreadable_json_file(): void
    {
        $method = new \ReflectionMethod(JsonLoader::class, 'readFile');

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Translation file not found: /nope.json');
        @$method->invoke(new JsonLoader(), '/nope.json');
    }

    public function test_exception_message_without_a_reason(): void
    {
        $this->assertSame('Invalid translation file: a.php', TranslationException::invalidFile('a.php')->getMessage());
    }

    public function test_cached_loader(): void
    {
        $inner = $this->createMock(Loader::class);
        $inner->expects($this->exactly(2))->method('load')->willReturnMap([['en', 'app', ['a' => 'A']], ['en', 'empty', []]]);
        $inner->expects($this->once())->method('namespaces')->with('en')->willReturn(['app']);
        $inner->expects($this->once())->method('addPath')->with('/path', 'ns');
        $cache = $this->memoryCache();
        $loader = new CachedLoader($inner, $cache, 60, 'p:');

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(['a' => 'A'], $loader->load('en', 'app'));
            $this->assertSame([], $loader->load('en', 'empty'), 'an empty group is cached as well');
            $this->assertSame(['app'], $loader->namespaces('en'));
        }

        $loader->addPath('/path', 'ns');
        $this->assertSame($inner, $loader->getLoader());
        $this->assertSame(['p:en:app' => 60, 'p:en:empty' => 60, 'p:namespaces:en' => 60], $cache->ttls);
    }

    public function test_cached_loader_flushes_one_group(): void
    {
        $cache = $this->memoryCache();
        $inner = $this->createStub(Loader::class);
        $inner->method('load')->willReturn(['x' => 'X']);
        $loader = new CachedLoader($inner, $cache);
        $loader->load('en', 'app');
        $loader->load('en', 'auth');

        $this->assertTrue($loader->flush('en', 'app'));
        $this->assertSame(['trans:en:auth'], array_keys($cache->items));
    }

    public function test_cached_loader_flushes_everything(): void
    {
        $cache = $this->memoryCache();
        $inner = $this->createMock(Loader::class);
        $inner->expects($this->exactly(4))->method('load')->willReturn(['x' => 'X']);
        $inner->expects($this->exactly(2))->method('namespaces')->willReturn(['app']);
        $loader = new CachedLoader($inner, $cache);

        for ($i = 0; $i < 2; $i++) {
            foreach ([1, 2] as $ignored) {
                $loader->load('en', 'app');
                $loader->load('vi', 'app');
                $loader->namespaces('en');
            }
            $this->assertTrue($loader->flush());
        }
    }

    public function test_flush_re_reads_changed_files(): void
    {
        $files = new ArrayLoader();
        $files->addPath($this->lang);
        $loader = new CachedLoader($files, $this->memoryCache());
        $write = fn (string $value) => $this->writePhp('lang/vi/app.php', ['v' => $value]);
        $write('0');
        $this->assertSame(['v' => '0'], $loader->load('vi', 'app'));

        // Twice each: a flush must also work after another flush.
        foreach ([['vi'], ['vi'], [], [], ['vi', 'app'], ['vi', 'app'], ['vi'], []] as $i => $arguments) {
            $before = $loader->load('vi', 'app');
            $write((string) ($i + 1));
            $loader->flush('en');
            $this->assertSame($before, $loader->load('vi', 'app'), 'flushing en leaves vi alone');
            $loader->flush(...$arguments);
            $this->assertSame(['v' => (string) ($i + 1)], $loader->load('vi', 'app'));
        }
    }

    public function test_flush_refreshes_the_list_of_groups(): void
    {
        $files = new ArrayLoader();
        $files->addPath($this->lang);
        $loader = new CachedLoader($files, $this->memoryCache());
        $this->assertSame([], $loader->namespaces('vi'));

        foreach ([['vi', 'a'], ['vi'], []] as $i => $arguments) {
            $this->writePhp("lang/vi/g$i.php", []);
            $loader->flush(...$arguments);
            $this->assertCount($i + 1, $loader->namespaces('vi'));
        }
    }

    /** Otherwise entries from before the flush would come back to life. */
    public function test_the_version_outlives_the_entries(): void
    {
        foreach ([60 => 120, 0 => 0] as $ttl => $expected) {
            $cache = $this->memoryCache();
            $loader = new CachedLoader($this->createStub(Loader::class), $cache, $ttl);
            $loader->flush();
            $loader->flush('vi');
            $this->assertSame(['trans:version' => $expected, 'trans:version:vi' => $expected], $cache->ttls);
        }
    }

    public function test_flushing_translations_keeps_the_rest_of_the_application_cache(): void
    {
        $cache = $this->memoryCache();
        $inner = $this->createStub(Loader::class);
        $inner->method('load')->willReturn(['x' => 'X']);
        $loader = new CachedLoader($inner, $cache);
        $cache->set('user:1', 'data');
        $loader->load('en', 'app');
        $loader->flush();

        $this->assertSame('data', $cache->get('user:1'));
    }

    public function test_flushing_one_locale_keeps_the_others(): void
    {
        $cache = $this->memoryCache();
        $inner = $this->createStub(Loader::class);
        $loads = [];
        $inner->method('load')->willReturnCallback(static function (string $locale) use (&$loads): array {
            $loads[] = $locale;

            return ['x' => 'X'];
        });
        $loader = new CachedLoader($inner, $cache);
        $loader->load('en', 'app');
        $loader->load('vi', 'app');
        $loader->flush('vi');

        $loader->load('en', 'app');
        $loader->load('vi', 'app');

        $this->assertSame(['en', 'vi', 'vi'], $loads, 'only vi is read again');
    }

    /** With gaps in the keys, json_encode() produces an object instead of a list. */
    public function test_namespaces_is_a_list(): void
    {
        $this->writePhp('lang/en/app.php', []);
        $this->writePhp('more/en/app.php', []);
        $this->writePhp('more/en/auth.php', []);
        $loader = new ArrayLoader();
        $loader->addPath($this->lang);
        $loader->addPath($this->root.'/more');

        $this->assertSame(['app', 'auth'], $loader->namespaces('en'));
    }

    public function test_adding_a_path_again_moves_it_to_the_end(): void
    {
        $this->writePhp('a/en/app.php', ['x' => 'a']);
        $this->writePhp('b/en/app.php', ['x' => 'b']);
        $loader = new ArrayLoader();

        foreach (['a' => 'a', 'b' => 'b', 'a/' => 'a'] as $path => $expected) {
            $loader->addPath($this->root.'/'.$path);
            $this->assertSame(['x' => $expected], $loader->load('en', 'app'));
        }

        $this->assertCount(2, (new \ReflectionProperty($loader, 'paths'))->getValue($loader)['*']);
    }

    public function test_clearing_the_memory_of_a_cached_loader_keeps_the_store(): void
    {
        $this->writePhp('lang/en/app.php', ['x' => '1']);
        $files = new ArrayLoader();
        $files->addPath($this->lang);
        $cache = $this->memoryCache();
        $loader = new CachedLoader($files, $cache);
        $loader->load('en', 'app');
        $this->writePhp('lang/en/app.php', ['x' => '2']);
        $loader->clearCache('en', 'app');

        $this->assertSame(['x' => '1'], $loader->load('en', 'app'));
        $this->assertSame(['x' => '2'], $files->load('en', 'app'));
        $this->assertCount(1, $cache->items);
    }

    /** These files exist, so only the name check keeps them from being read. */
    public function test_unsafe_names_are_refused_even_when_the_file_exists(): void
    {
        $this->writePhp('lang/en/admin/users.php', ['x' => 'X']);
        $this->writePhp('lang/en/back\\slash.php', ['x' => 'X']);
        $loader = new ArrayLoader();
        $loader->addPath($this->lang);

        $this->assertSame(['x' => 'X'], $loader->load('en', 'admin/users'));

        foreach ([['en/admin', 'users'], ['en', 'back\\slash'], ['en', './admin/users'], ['en', 'admin//users'], ['en', '/admin/users'], ['.', 'en/admin/users'], ['', 'en/admin/users']] as [$locale, $group]) {
            $this->assertSame([], $loader->load($locale, $group), "[$locale] [$group]");
        }

        $this->assertSame([], $loader->namespaces('en/admin'));
    }
}
