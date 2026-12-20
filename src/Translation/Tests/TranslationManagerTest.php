<?php

namespace Ryra\Core\Translation\Tests;

use PHPUnit\Framework\Attributes\Group;
use Psr\SimpleCache\CacheInterface;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Contracts\Database\ConnectionManager;
use Ryra\Core\Contracts\Translation\Translator as TranslatorContract;
use Ryra\Core\Database\Connection;
use Ryra\Core\Translation\Loader\ArrayLoader;
use Ryra\Core\Translation\Loader\CachedLoader;
use Ryra\Core\Translation\Loader\DatabaseLoader;
use Ryra\Core\Translation\Loader\JsonLoader;
use Ryra\Core\Translation\TranslationManager;
use Ryra\Core\Translation\Translator;

class TranslationManagerTest extends TranslationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->writePhp('lang/vi/messages.php', ['welcome' => 'Chào :name']);
        $this->writePhp('lang/en/messages.php', ['welcome' => 'Hi :name']);
    }

    private function manager(): TranslationManager
    {
        return $this->app->get('translation');
    }

    /** Register a cache service that records which store was asked for. */
    private function registerCache(CacheInterface $store): object
    {
        $service = new class($store) {
            public array $asked = [];

            public function __construct(private CacheInterface $store)
            {
            }

            public function driver(?string $name = null): CacheInterface
            {
                $this->asked[] = $name;

                return $this->store;
            }
        };
        $this->app->singleton('cache', static fn () => $service);

        return $service;
    }

    public function test_services_and_helpers(): void
    {
        $this->boot();

        $this->assertSame($this->manager(), $this->app->get(TranslationManager::class));
        $this->assertSame(translator(), $this->app->get(TranslatorContract::class));
        $this->assertSame(translator(), $this->manager()->translator());
        $this->assertSame(translator(), t());
        $this->assertSame('Chào An', t('messages.welcome', ['name' => 'An']));
        $this->assertSame('Hi An', t('messages.welcome', ['name' => 'An'], 'en'));
        $this->assertSame('vi', App::getLocale());
    }

    public function test_the_configuration_reaches_the_translator(): void
    {
        $this->boot(['locale' => 'en', 'fallback' => 'vi', 'available_locales' => ['en', 'vi', 'ja']]);

        $this->assertSame('en', translator()->getDefaultLocale());
        $this->assertSame('vi', translator()->getFallback());
        $this->assertSame(['en', 'vi', 'ja'], $this->manager()->getAvailableLocales());
        $this->assertInstanceOf(ArrayLoader::class, translator()->getLoader());
    }

    public function test_defaults_without_configuration(): void
    {
        (new \ReflectionProperty(App::class, 'basePath'))->setValue($this->app, $this->root);
        $store = $this->memoryCache();
        $this->registerCache($store);
        $repository = new Repository();
        $repository->set('translation', ['cache' => ['enabled' => true]]);
        $this->app->singleton('config', static fn () => $repository);
        $manager = new TranslationManager($this->app);

        $this->assertSame('array', $manager->getDefaultDriver());
        $this->assertSame(['vi', 'en'], $manager->getAvailableLocales());
        $this->assertSame('en', $manager->translator()->getDefaultLocale());
        $this->assertSame('en', $manager->translator()->getFallback());
        $this->assertSame('Hi :name', $manager->get('messages.welcome', [], 'en'));
        $this->assertSame(['trans:en:messages' => 3600], $store->ttls);
    }

    public function test_calls_are_forwarded_to_the_translator(): void
    {
        $this->boot();

        $this->assertSame('Chào An', $this->manager()->get('messages.welcome', ['name' => 'An']));
    }

    public function test_json_driver(): void
    {
        $this->write('lang/vi/messages.json', '{"welcome": "JSON"}');
        $this->boot(['driver' => 'json']);

        $this->assertInstanceOf(JsonLoader::class, translator()->getLoader());
        $this->assertSame('JSON', t('messages.welcome'));
    }

    public function test_a_named_driver_does_not_replace_the_default_translator(): void
    {
        $this->boot();
        $default = $this->manager()->translator();
        $json = $this->manager()->translator('json');

        $this->assertInstanceOf(JsonLoader::class, $json->getLoader());
        $this->assertNotSame($default, $json);
        $this->assertSame($default, $this->manager()->translator());
    }

    public function test_the_default_path_is_the_lang_folder_of_the_application(): void
    {
        $cwd = getcwd();
        // Not setBasePath(): it would also change the global proxy managers.
        (new \ReflectionProperty(App::class, 'basePath'))->setValue($this->app, $this->root);
        $this->boot(['paths' => []]);

        $this->assertSame('Chào An', t('messages.welcome', ['name' => 'An']));
        $this->assertSame($cwd, getcwd());
    }

    public function test_database_driver(): void
    {
        $connection = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
        $database = $this->createMock(ConnectionManager::class);
        $database->expects($this->once())->method('getConnection')->with('reports')->willReturn($connection);
        $this->app->singleton('database', static fn () => $database);
        $this->boot(['driver' => 'database', 'drivers' => ['database' => ['connection' => 'reports', 'table' => 'texts']]]);

        $loader = translator()->getLoader();

        $this->assertInstanceOf(DatabaseLoader::class, $loader);
        $this->assertSame('texts', (new \ReflectionProperty($loader, 'table'))->getValue($loader));
        $this->assertSame($connection, (new \ReflectionProperty($loader, 'connection'))->getValue($loader));
    }

    public function test_cache_is_off_by_default(): void
    {
        $store = $this->memoryCache();
        $this->registerCache($store);
        $this->boot();
        t('messages.welcome');

        $this->assertSame([], $store->items);
    }

    public function test_cache(): void
    {
        $store = $this->memoryCache();
        $service = $this->registerCache($store);
        $this->boot(['cache' => ['enabled' => true, 'driver' => 'redis', 'ttl' => 60, 'prefix' => 'tr:']]);

        $this->assertInstanceOf(CachedLoader::class, translator()->getLoader());
        $this->assertSame('Chào :name', t('messages.welcome'));
        $this->assertSame(['tr:vi:messages' => 60], $store->ttls);
        $this->assertSame(['redis'], $service->asked);
    }

    public function test_cache_uses_the_default_store_when_none_is_named(): void
    {
        $service = $this->registerCache($this->memoryCache());
        $this->boot(['cache' => ['enabled' => true]]);
        translator();

        $this->assertSame([null], $service->asked);
    }

    public function test_cache_is_skipped_when_the_application_has_no_cache(): void
    {
        $this->boot(['cache' => ['enabled' => true]]);

        $this->assertInstanceOf(ArrayLoader::class, translator()->getLoader());
    }

    public function test_flush_builds_a_new_translator(): void
    {
        $this->boot();
        $this->manager()->flush();
        $before = $this->manager()->translator();
        $this->manager()->flush();

        $this->assertNotSame($before, $this->manager()->translator());
    }

    #[Group('known-bug')]
    public function test_flush_reaches_the_t_helper(): void
    {
        $this->boot();
        $this->assertSame('Chào :name', t('messages.welcome'));

        $this->writePhp('lang/vi/messages.php', ['welcome' => 'Changed']);
        $this->manager()->flush();

        $this->assertSame('Changed', t('messages.welcome'));
    }

    #[Group('known-bug')]
    public function test_each_file_is_read_once(): void
    {
        $GLOBALS['translationFileReads'] = 0;
        $this->write('lang/vi/counted.php', '<?php $GLOBALS["translationFileReads"]++; return ["x" => "X"];');
        $this->boot();
        t('counted.x');
        $reads = $GLOBALS['translationFileReads'];
        unset($GLOBALS['translationFileReads']);

        $this->assertSame(1, $reads);
    }

    #[Group('known-bug')]
    public function test_database_driver_without_a_database_explains_the_problem(): void
    {
        $this->boot(['driver' => 'database']);

        try {
            translator();
            $this->fail('No exception');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString('on null', $e->getMessage());
        }
    }
}
