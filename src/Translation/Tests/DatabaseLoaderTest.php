<?php

namespace Ryra\Core\Translation\Tests;

use Ryra\Core\Database\DB;
use Ryra\Core\Database\Tests\DatabaseTestCase;
use Ryra\Core\Translation\Exceptions\TranslationException;
use Ryra\Core\Translation\Loader\DatabaseLoader;
use Ryra\Core\Translation\MessageSelector;
use Ryra\Core\Translation\Translator;

class DatabaseLoaderTest extends DatabaseTestCase
{
    private DatabaseLoader $loader;

    protected function createSchema(): void
    {
        $this->loader = new DatabaseLoader(DB::connection());
    }

    private function translate(string $key): string|array
    {
        return (new Translator($this->loader, new MessageSelector(), 'en', 'en'))->get($key, [], 'en');
    }

    public function test_reading_and_writing(): void
    {
        $this->assertSame([], $this->loader->load('en', 'app'));
        $this->assertTrue($this->loader->set('en', 'app', 'hi', 'Hello'));
        $this->assertTrue($this->loader->set('en', 'app', 'hi', 'Hi'));
        $this->assertTrue($this->loader->setMany('en', 'app', ['bye' => 'Bye']));
        $this->assertTrue($this->loader->setMany('en', 'app', []));
        $this->assertEquals(['hi' => 'Hi', 'bye' => 'Bye'], $this->loader->load('en', 'app'));
        $this->assertSame([], $this->loader->load('vi', 'app'));
        $this->assertSame(['app'], $this->loader->namespaces('en'));

        $this->assertTrue($this->loader->delete('en', 'app', 'hi'));
        $this->assertFalse($this->loader->delete('en', 'app', 'hi'));
        $this->assertSame(['bye' => 'Bye'], $this->loader->load('en', 'app'));
        $this->assertTrue($this->loader->deleteNamespace('en', 'app'));
        $this->assertFalse($this->loader->deleteNamespace('en', 'app'));
        $this->assertSame([], $this->loader->load('en', 'app'));
    }

    public function test_text_is_stored_unchanged(): void
    {
        foreach (["Xin chào 👋", "a'b\"c\\d", "x\ny", ''] as $text) {
            $this->loader->set('en', 'app', 'k', $text);
            $this->assertSame(['k' => $text], $this->loader->load('en', 'app'));
        }
    }

    public function test_import(): void
    {
        $this->assertSame(2, $this->loader->import('en', 'app', ['a' => '1', 'b' => '2']));
        $this->assertSame(1, $this->loader->import('en', 'app', ['a' => 'x', 'c' => '3']));
        $this->assertSame('1', $this->translate('app.a'), 'existing texts are kept');
        $this->assertSame(1, $this->loader->import('en', 'app', ['a' => 'x'], true));
        $this->assertSame('x', $this->translate('app.a'));
        $this->assertSame(0, $this->loader->import('en', 'app', []));
        $this->assertSame(1200, $this->loader->import('en', 'big', array_fill_keys(array_map(static fn (int $i): string => "k$i", range(1, 1200)), 'x')));
    }

    public function test_clear_cache(): void
    {
        $this->loader->addPath('/ignored');
        $this->loader->set('en', 'app', 'k', '0');
        $this->loader->load('en', 'app');

        foreach ([['en', 'app'], ['en'], []] as $i => $arguments) {
            $value = (string) ($i + 1);
            DB::table('translations')->update(['value' => $value]);
            $this->assertNotSame($value, $this->loader->load('en', 'app')['k'], 'kept in memory');
            $this->loader->clearCache(...$arguments);
            $this->assertSame($value, $this->loader->load('en', 'app')['k']);
        }
    }

    public function test_a_dotted_key(): void
    {
        $this->loader->set('en', 'app', 'cart.empty', 'Empty');

        $this->assertSame('Empty', $this->translate('app.cart.empty'));
    }

    public function test_import_skips_what_is_not_a_text(): void
    {
        $this->assertSame(1, $this->loader->import('en', 'app', ['title' => 'T', 'cart' => ['empty' => 'Empty'], 'n' => 5]));
        $this->assertSame(['title' => 'T'], $this->loader->load('en', 'app'));
    }

    public function test_set_many_rejects_what_is_not_a_text(): void
    {
        foreach ([['empty' => 'Empty'], null, new \stdClass()] as $value) {
            try {
                $this->loader->setMany('en', 'app', ['ok' => 'OK', 'cart' => $value]);
                $this->fail('accepted '.get_debug_type($value));
            } catch (TranslationException $e) {
                $this->assertSame('Translation [cart] must be a string, '.get_debug_type($value).' given', $e->getMessage());
            }
        }

        $this->assertSame([], $this->loader->load('en', 'app'), 'nothing is written');
        $this->loader->setMany('en', 'app', ['n' => 5]);
        $this->assertSame(['n' => '5'], $this->loader->load('en', 'app'));
    }
}
