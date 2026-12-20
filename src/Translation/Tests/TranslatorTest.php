<?php

namespace Ryra\Core\Translation\Tests;

use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Contracts\Translation\Loader;
use Ryra\Core\Translation\Exceptions\TranslationException;
use Ryra\Core\Translation\Loader\ArrayLoader;
use Ryra\Core\Translation\MessageSelector;
use Ryra\Core\Translation\Translator;
use Swoole\Coroutine;

class TranslatorTest extends TranslationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->boot();
        $this->writePhp('lang/en/messages.php', [
            'welcome' => 'Hi :name',
            'only_en' => 'English only',
            'apples' => ':count apple|:count apples',
            'items' => '{0} No products|{1} One product|[2,*] :count products',
            'cart' => ['empty' => 'Cart is empty', 'deep' => ['er' => 'Deeper']],
            'flat.key' => 'Flat',
            'number' => 42,
            'nothing' => null,
        ]);
        $this->writePhp('lang/vi/messages.php', [
            'welcome' => 'Chào :name',
            'case' => ':name/:Name/:NAME/{name}',
            'cart' => ['empty' => 'Giỏ hàng trống'],
        ]);
        $this->writePhp('lang/en/auth.php', ['failed' => 'Wrong password']);
    }

    public function test_get_by_group_and_nested_key(): void
    {
        $t = $this->fileTranslator();

        $this->assertSame('Wrong password', $t->get('auth.failed', [], 'en'));
        $this->assertSame('Giỏ hàng trống', $t->get('messages.cart.empty'));
        $this->assertSame('Deeper', $t->get('messages.cart.deep.er', [], 'en'));
        $this->assertSame('Flat', $t->get('messages.flat.key', [], 'en'), 'a key containing a dot');
        $this->assertSame('42', $t->get('messages.number', [], 'en'));
        $this->assertSame(['er' => 'Deeper'], $t->get('messages.cart.deep', ['x' => 1], 'en'));
    }

    public function test_a_key_without_group_is_read_from_messages(): void
    {
        $this->assertSame('English only', $this->fileTranslator()->get('only_en', [], 'en'));
    }

    public function test_a_double_colon_separates_the_group(): void
    {
        $this->writePhp('lang/en/odd.php', ['a::b' => 'Odd']);

        $this->assertSame('Deeper', $this->fileTranslator()->get('messages::cart.deep.er', [], 'en'));
        $this->assertSame('Odd', $this->fileTranslator()->get('odd::a::b', [], 'en'), 'only the first one counts');
    }

    public function test_an_unknown_key_is_returned_unchanged(): void
    {
        $t = $this->fileTranslator();

        foreach (['messages.nope', 'nope.nope', 'messages.welcome.too.deep', 'messages.nothing', 'messages.', 'Hello. World', 'nope', ''] as $key) {
            $this->assertSame($key, $t->get($key, ['name' => 'An']));
        }
    }

    public function test_the_fallback_locale(): void
    {
        $t = $this->fileTranslator();

        $this->assertSame('English only', $t->get('messages.only_en'));
        $this->assertSame('Deeper', $t->get('messages.cart.deep.er'), 'key by key, inside a partly translated array');
        $this->assertSame('messages.case', $t->get('messages.case', [], 'en'), 'the fallback does not borrow from other locales');

        $t->setFallback('vi');
        $this->assertSame('vi', $t->getFallback());
        $this->assertSame('an/An/AN/an', $t->get('messages.case', ['name' => 'an'], 'en'));
    }

    public function test_has(): void
    {
        $t = $this->fileTranslator();

        $this->assertTrue($t->has('messages.welcome'));
        $this->assertTrue($t->has('messages.cart'));
        $this->assertTrue($t->has('messages.only_en', 'vi'), 'the fallback counts');
        $this->assertFalse($t->has('messages.nope'));
        $this->assertFalse($t->has('messages.case', 'en'));
    }

    public function test_replaces_parameters(): void
    {
        $t = $this->fileTranslator();

        $this->assertSame('an/An/AN/an', $t->get('messages.case', ['name' => 'an']));
        $this->assertSame('Chào An', $t->get('messages.welcome', [':name' => 'An']), 'the colon is optional');
        $this->assertSame('Chào :name', $t->get('messages.welcome'));
        $this->assertSame('Chào :name', $t->get('messages.welcome', ['other' => 'x']));
        $this->assertSame('Chào ', $t->get('messages.welcome', ['name' => null]));
        $this->assertSame('Chào 5', $t->get('messages.welcome', ['name' => 5]));
        $this->assertSame('Chào 2', $t->get('messages.welcome', ['name' => ['a', 'b']]), 'arrays are counted');
        $this->assertSame('Chào 3', $t->get('messages.welcome', ['name' => new \ArrayObject([1, 2, 3])]));
        $this->assertSame('Chào :name', $t->get('messages.welcome', ['name' => new \stdClass()]));
    }

    public function test_a_value_is_never_replaced_twice(): void
    {
        $this->assertSame('Chào :other', $this->fileTranslator()->get('messages.welcome', ['name' => ':other', 'other' => 'x']));
    }

    public function test_the_longest_placeholder_wins(): void
    {
        $this->writePhp('lang/en/long.php', ['x' => ':name :name_full']);

        $this->assertSame('a b', $this->fileTranslator()->get('long.x', ['name' => 'a', 'name_full' => 'b'], 'en'));
    }

    public function test_pluralizes_with_count(): void
    {
        $t = $this->fileTranslator();
        $expected = [[0, 'No products'], [1, 'One product'], [5, '5 products'], ['5', '5 products'], [[1, 2], '2 products'], [new \ArrayObject([1]), 'One product'], [1.0, 'One product']];

        foreach ($expected as [$count, $text]) {
            $this->assertSame($text, $t->get('messages.items', ['count' => $count], 'en'));
        }

        $this->assertSame('Hi An', $t->get('messages.welcome', ['name' => 'An', 'count' => 2], 'en'));
        $this->assertSame(':count apple|:count apples', $t->get('messages.apples', [], 'en'), 'without a count the text is returned as written');
    }

    public function test_the_default_locale(): void
    {
        $this->assertSame('en', $this->fileTranslator('en')->getLocale());
    }

    public function test_defaults_without_configuration(): void
    {
        $repository = new Repository();
        $instance = new \ReflectionProperty(App::class, 'instance');
        $instance->setValue(null, null);
        App::getInstance()->singleton('config', static fn () => $repository);
        $t = $this->fileTranslator();

        $this->assertSame('vi', $t->getLocale());
        $this->assertSame(['vi', 'en'], $t->getAvailableLocales());

        $repository->set('translation', ['locale' => 'ja', 'available_locales' => ['ja']]);
        $this->assertSame(['ja'], $t->getAvailableLocales());
    }

    public function test_locale_is_kept_per_coroutine(): void
    {
        $t = $this->fileTranslator();
        $wrong = [];

        Coroutine\run(function () use ($t, &$wrong): void {
            for ($i = 0; $i < 100; $i++) {
                Coroutine::create(function () use ($t, $i, &$wrong): void {
                    $locale = $i % 2 ? 'en' : 'vi';
                    $t->setLocale($locale);
                    Coroutine::sleep(0.001);

                    if ($t->getLocale() !== $locale || $t->get('messages.welcome', ['name' => 'An']) !== ($i % 2 ? 'Hi An' : 'Chào An')) {
                        $wrong[] = $i;
                    }
                });
            }
        });

        $this->assertSame([], $wrong);
        $this->assertSame('vi', $t->getLocale());
    }

    public function test_only_available_locales_are_accepted(): void
    {
        $t = $this->fileTranslator();

        $this->assertSame(['vi', 'en'], $t->getAvailableLocales());
        $this->assertTrue($t->isValidLocale('en'));

        foreach (['setLocale', 'setFallback', 'setDefaultLocale'] as $method) {
            foreach (['ja', 'EN', '', '../vi'] as $locale) {
                try {
                    $t->$method($locale);
                    $this->fail("$method accepted [$locale]");
                } catch (TranslationException $e) {
                    $this->assertSame('Invalid locale: '.$locale, $e->getMessage());
                }
            }
        }
    }

    public function test_each_group_is_loaded_once(): void
    {
        $loader = $this->createMock(Loader::class);
        $loader->expects($this->exactly(2))->method('load')->willReturnMap([
            ['en', 'a', ['x' => 'X']],
            ['en', 'empty', []],
        ]);
        $t = new Translator($loader, new MessageSelector(), 'en', 'en');

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('X', $t->get('a.x', [], 'en'));
            $this->assertSame('empty.x', $t->get('empty.x', [], 'en'));
        }
    }

    public function test_accessors(): void
    {
        $loader = new ArrayLoader();
        $selector = new MessageSelector();
        $t = new Translator($loader, $selector);

        $this->assertSame($loader, $t->getLoader());
        $this->assertSame($selector, $t->getSelector());
        $this->assertSame('vi', $t->getDefaultLocale());
        $this->assertSame('en', $t->getFallback());
        $t->setDefaultLocale('en');
        $this->assertSame('en', $t->getDefaultLocale());
    }

    public function test_add_path_before_the_group_is_loaded(): void
    {
        $this->writePhp('more/en/extra.php', ['x' => 'Extra']);
        $t = $this->fileTranslator();
        $t->addPath($this->root.'/more');

        $this->assertSame('Extra', $t->get('extra.x', [], 'en'));
    }

    public function test_flush_asks_the_loader_again(): void
    {
        $loader = $this->createStub(Loader::class);
        $loader->method('load')->willReturnOnConsecutiveCalls(['x' => 'old'], ['x' => 'new']);
        $t = new Translator($loader, new MessageSelector(), 'en', 'en');

        $this->assertSame('old', $t->get('a.x', [], 'en'));
        $t->flush();
        $this->assertSame('new', $t->get('a.x', [], 'en'));
    }

    public function test_flush_picks_up_a_changed_file(): void
    {
        $t = $this->fileTranslator();
        $this->assertSame('Wrong password', $t->get('auth.failed', [], 'en'));

        $this->writePhp('lang/en/auth.php', ['failed' => 'Changed']);
        $t->flush();

        $this->assertSame('Changed', $t->get('auth.failed', [], 'en'));
    }

    public function test_add_path_after_the_group_is_loaded(): void
    {
        $t = $this->fileTranslator();
        $t->get('messages.welcome', [], 'en');
        $this->writePhp('more/en/messages.php', ['extra' => 'Extra']);
        $t->addPath($this->root.'/more');

        $this->assertSame('Extra', $t->get('messages.extra', [], 'en'));
    }

    public function test_a_key_cannot_read_files_outside_the_language_folder(): void
    {
        $this->writePhp('secret.php', ['key' => 'TOP SECRET']);

        $this->assertSame('../../secret::key', $this->fileTranslator()->get('../../secret::key', [], 'en'));
    }

    public function test_a_locale_cannot_read_files_outside_the_language_folder(): void
    {
        $this->writePhp('secret.php', ['key' => 'TOP SECRET']);

        $this->assertNotSame('TOP SECRET', $this->fileTranslator()->get('secret.key', [], '..'));
    }

    public function test_a_fallback_text_uses_the_plural_rule_of_its_own_language(): void
    {
        $this->assertSame('5 apples', $this->fileTranslator()->get('messages.apples', ['count' => 5], 'vi'));
    }

    public function test_capitalizes_vietnamese_values(): void
    {
        $this->assertSame('ánh/Ánh/ÁNH/ánh', $this->fileTranslator()->get('messages.case', ['name' => 'ánh']));
    }

    public function test_a_count_that_is_not_a_number_does_not_crash(): void
    {
        $this->assertIsString($this->fileTranslator()->get('messages.apples', ['count' => 'abc'], 'en'));
    }

    public function test_a_stringable_parameter(): void
    {
        $name = new class {
            public function __toString(): string
            {
                return 'An';
            }
        };

        $this->assertSame('Chào An', $this->fileTranslator()->get('messages.welcome', ['name' => $name]));
    }

    public function test_set_default_locale_changes_the_locale(): void
    {
        $t = $this->fileTranslator();
        $t->setDefaultLocale('en');

        $this->assertSame('en', $t->getLocale());
    }

    /** Console commands and tests run outside a coroutine. */
    public function test_set_locale_outside_a_coroutine(): void
    {
        App::setLocale('en');

        $this->assertSame('en', App::getLocale());
    }

    public function test_unknown_groups_do_not_pile_up_in_memory(): void
    {
        $t = $this->fileTranslator();
        $largest = 0;

        for ($i = 0; $i < 5000; $i++) {
            $t->get("unknown$i.key", [], "xx$i");
            $largest = max($largest, count($this->property($t, 'missing')));
        }

        $this->assertSame(1000, $largest);
        $this->assertSame([], $this->property($t, 'loaded'));
        $this->assertSame([], $this->property($t->getLoader(), 'loaded'));
    }

    private function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    /** Paths registered for a vendor: "vendor::file.key". */
    public function test_vendor_namespace(): void
    {
        $this->writePhp('shop/en/admin.php', ['title' => 'Admin']);
        $t = $this->fileTranslator();
        $t->addPath($this->root.'/shop', 'shop');

        $this->assertSame('Admin', $t->get('shop::admin.title', [], 'en'));
        $this->assertSame('Admin', $t->get('shop::admin.title', [], 'vi'), 'through the fallback');
        $this->assertTrue($t->has('shop::admin.title'));
        $this->assertSame('other::admin.title', $t->get('other::admin.title', [], 'en'));
        $this->assertSame('shop::../admin.title', $t->get('shop::../admin.title', [], 'en'));
    }

    public function test_paths_that_leave_the_language_folder_are_never_read(): void
    {
        $this->writePhp('secret.php', ['key' => 'TOP SECRET']);
        $this->writePhp('lang/en/admin/users.php', ['title' => 'Users']);
        $t = $this->fileTranslator();

        foreach (['../../secret', 'admin/../../../secret', './../../secret', '/../../secret', '..\\..\\secret', "../../secret\0", 'admin//users'] as $group) {
            $this->assertSame("$group::key", $t->get("$group::key", [], 'en'));
        }
        foreach (['..', '.', '', 'en/..', '../lang/..', "..\0"] as $locale) {
            $this->assertSame('secret.key', $t->get('secret.key', [], $locale));
            $this->assertSame([], $t->getLoader()->namespaces($locale));
        }

        $this->assertSame('Users', $t->get('admin/users.title', [], 'en'), 'subfolders still work');
    }

    public function test_has_when_the_text_equals_its_key(): void
    {
        $this->writePhp('lang/en/same.php', ['ok' => 'same.ok']);

        $this->assertTrue($this->fileTranslator()->has('same.ok', 'en'));
    }

    public function test_counts_that_are_not_numbers_are_zero(): void
    {
        $t = $this->fileTranslator();
        $number = new class {
            public function __toString(): string
            {
                return '5';
            }
        };

        foreach (['abc', '', null, false, new \stdClass()] as $count) {
            $this->assertSame('No products', $t->get('messages.items', ['count' => $count], 'en'));
        }

        $this->assertSame('One product', $t->get('messages.items', ['count' => true], 'en'));
        $this->assertSame('5 products', $t->get('messages.items', ['count' => $number], 'en'));
        $this->assertSame('1.5 products', $t->get('messages.items', ['count' => '1.5'], 'en'));
    }

    public function test_a_locale_set_outside_a_coroutine_does_not_reach_requests(): void
    {
        $t = $this->fileTranslator();
        $t->setLocale('en');
        $seen = null;

        Coroutine\run(function () use ($t, &$seen): void {
            $seen = $t->getLocale();
        });

        $this->assertSame('vi', $seen);
        $this->assertSame('en', $t->getLocale());
    }
}
