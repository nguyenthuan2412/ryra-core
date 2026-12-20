<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Session\Session;

final class SessionTest extends TestCase
{
    private const ID = 'abcdefghijabcdefghijabcdefghijabcdefghij';

    private ArraySessionHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new ArraySessionHandler();
    }

    private function start(?string $id = self::ID, string $serialization = 'php'): Session
    {
        $session = new Session('sid', $this->handler, $id, $serialization);
        $this->assertTrue($session->start());

        return $session;
    }

    private function nextRequest(Session $session): Session
    {
        $session->save();

        return $this->start($session->getId());
    }

    /* ---------------- identity ---------------- */

    public function test_a_session_without_id_gets_a_random_valid_one(): void
    {
        $a = new Session('sid', $this->handler);
        $b = new Session('sid', $this->handler);

        $this->assertTrue($a->isValidId($a->getId()));
        $this->assertSame($a->getId(), $a->id());
        $this->assertNotSame($a->getId(), $b->getId());
    }

    public function test_name_handler_and_started_state(): void
    {
        $session = new Session('sid', $this->handler, self::ID);
        $this->assertSame('sid', $session->getName());
        $this->assertSame($this->handler, $session->getHandler());
        $this->assertFalse($session->isStarted());

        $session->setName('other');
        $this->assertSame('other', $session->getName());

        $session->start();
        $this->assertTrue($session->isStarted());
        $session->save();
        $this->assertFalse($session->isStarted());
    }

    public function test_set_id_replaces_an_invalid_id(): void
    {
        $session = new Session('sid', $this->handler);

        $session->setId(self::ID);
        $this->assertSame(self::ID, $session->getId());

        foreach (['', 'short', \str_repeat('a', 39), \str_repeat('a', 41), '../' . \str_repeat('a', 37)] as $invalid) {
            $session->setId($invalid);
            $this->assertNotSame($invalid, $session->getId());
            $this->assertTrue($session->isValidId($session->getId()));
        }
    }

    /* ---------------- values ---------------- */

    public function test_put_get_forget_pull(): void
    {
        $session = $this->start();
        $session->put('cart', ['book' => 2]);
        $session->put('user.name', 'An');

        $this->assertSame(['book' => 2], $session->get('cart'));
        $this->assertSame(2, $session->get('cart.book'));
        $this->assertSame(['name' => 'An'], $session->get('user'));
        $this->assertNull($session->get('missing'));
        $this->assertSame('default', $session->get('missing', 'default'));

        $this->assertSame('An', $session->pull('user.name'));
        $this->assertNull($session->get('user.name'));
        $this->assertSame('none', $session->pull('user.name', 'none'));

        $session->forget('cart.book');
        $this->assertSame([], $session->get('cart'));
        $session->forget('cart');
        $this->assertFalse($session->has('cart'));
    }

    public function test_has_needs_every_key_and_has_any_needs_one(): void
    {
        $session = $this->start();
        $session->put('a', 0);
        $session->put('b', '');
        $session->put('none', null);

        $this->assertTrue($session->has('a'));
        $this->assertTrue($session->has(['a', 'b']));
        $this->assertFalse($session->has(['a', 'missing']));
        $this->assertFalse($session->has('none'));

        $this->assertTrue($session->hasAny(['missing', 'a']));
        $this->assertTrue($session->hasAny('missing', 'b'));
        $this->assertFalse($session->hasAny('missing', 'none'));
    }

    public function test_push_increment_decrement(): void
    {
        $session = $this->start();
        $session->push('viewed', 1);
        $session->push('viewed', 2);
        $this->assertSame([1, 2], $session->get('viewed'));

        $this->assertSame(1, $session->increment('visits'));
        $this->assertSame(5, $session->increment('visits', 4));
        $this->assertSame(4, $session->decrement('visits'));
        $this->assertSame(1, $session->decrement('visits', 3));
        $this->assertSame(1, $session->get('visits'));
        $this->assertSame(-1, $session->decrement('new'));
    }

    public function test_flush_deletes_everything_for_the_next_request_too(): void
    {
        $session = $this->start();
        $session->put('login', 1);
        $session = $this->nextRequest($session);
        $session->flush();
        $this->assertNull($session->get('login'));

        $this->assertNull($this->nextRequest($session)->get('login'));
    }

    /* ---------------- flash, old input, errors ---------------- */

    public function test_flash_is_readable_in_the_next_request_only(): void
    {
        $session = $this->start();
        $session->flash('success', 'Saved');
        $session->flash('other', 1);

        $session = $this->nextRequest($session);
        $this->assertTrue($session->has('success'));
        $this->assertSame('Saved', $session->get('success'));
        $this->assertSame(1, $session->get('other'));

        $session = $this->nextRequest($session);
        $this->assertNull($session->get('success'));
        $this->assertSame('default', $session->get('success', 'default'));
    }

    public function test_old_input(): void
    {
        $session = $this->start();
        $this->assertFalse($session->hasOldInput());
        $this->assertSame([], $session->getOldInput());
        $session->flashInput(['email' => 'a@b.c', 'address' => ['city' => 'Huế']]);

        $session = $this->nextRequest($session);
        $this->assertTrue($session->hasOldInput());
        $this->assertTrue($session->hasOldInput('email'));
        $this->assertFalse($session->hasOldInput('phone'));
        $this->assertSame('Huế', $session->getOldInput('address.city'));
        $this->assertSame('none', $session->getOldInput('phone', 'none'));
        $this->assertSame(['email' => 'a@b.c', 'address' => ['city' => 'Huế']], $session->getOldInput());

        $this->assertFalse($this->nextRequest($session)->hasOldInput());
    }

    public function test_errors_are_readable_in_the_next_request_only(): void
    {
        $session = $this->start();
        $session->setErrors(['items.0.name' => ['required']]);
        $this->assertSame([], $session->getErrors());

        $session = $this->nextRequest($session);
        $this->assertSame(['items.0.name' => ['required']], $session->getErrors());
        $this->assertSame([], $this->nextRequest($session)->getErrors());
    }

    /* ---------------- CSRF token ---------------- */

    public function test_the_token_is_stable_until_it_is_regenerated(): void
    {
        $session = $this->start();
        $token = $session->token();
        $this->assertSame(40, \strlen($token));
        $this->assertSame($token, $session->token());

        $session = $this->nextRequest($session);
        $this->assertSame($token, $session->token());

        $new = $session->regenerateToken();
        $this->assertNotSame($token, $new);
        $this->assertSame($new, $session->token());
        $this->assertSame($new, $this->nextRequest($session)->token());
    }

    public function test_token_is_created_when_missing_or_unusable(): void
    {
        $session = $this->start();

        foreach (['', 123, null] as $unusable) {
            $session->put('_token', $unusable);
            $token = $session->token();
            $this->assertSame(40, \strlen($token));
            $this->assertSame($token, $session->get('_token'));
        }

        $this->assertNotSame($session->token(), $session->token('form'));
    }

    /* ---------------- URL history ---------------- */

    public function test_previous_url(): void
    {
        $session = $this->start();
        $this->assertNull($session->getPreviousUrl());

        foreach (['/1', '/2', '/3'] as $url) {
            $session->setCurrentUrl($url);
        }

        $this->assertSame('/2', $session->getPreviousUrl());
        $this->assertSame('/1', $session->getPreviousUrl(2));
        $this->assertNull($session->getPreviousUrl(3));
    }

    public function test_only_the_last_ten_urls_are_kept(): void
    {
        $session = $this->start();
        foreach (\range(1, 13) as $i) {
            $session->setCurrentUrl("/$i");
        }

        $this->assertSame(['/4', '/5', '/6', '/7', '/8', '/9', '/10', '/11', '/12', '/13'], $session->get('_histories'));
    }

    /* ---------------- storage ---------------- */

    public function test_one_old_input_field_is_enough(): void
    {
        $session = $this->start();
        $session->flashInput(['email' => 'a@b.c']);

        $this->assertTrue($this->nextRequest($session)->hasOldInput());
    }

    public function test_used_flash_data_and_errors_are_not_stored_again(): void
    {
        $session = $this->start();
        $session->flash('success', 'flashed-value');
        $session->setErrors(['email' => 'error-value']);
        $session = $this->nextRequest($session);
        $this->assertStringContainsString('flashed-value', $this->handler->data[self::ID]);
        $session->save();

        $this->assertStringNotContainsString('flashed-value', $this->handler->data[self::ID]);
        $this->assertStringNotContainsString('error-value', $this->handler->data[self::ID]);
    }

    #[DataProvider('serializations')]
    public function test_data_round_trip(string $serialization): void
    {
        $data = ['text' => 'tiếng việt ✓', 'list' => [1, 2.5, true, null], 'nested' => ['a' => ['b' => 'c']]];
        $session = $this->start(serialization: $serialization);
        $session->put('data', $data);
        $session->save();

        $this->assertSame($data, $this->start(serialization: $serialization)->get('data'));
    }

    public static function serializations(): array
    {
        return [['php'], ['json']];
    }

    public function test_json_serialization_writes_json(): void
    {
        $session = $this->start(serialization: 'json');
        $session->put('a', 1);
        $session->save();

        $this->assertSame(1, \json_decode($this->handler->data[self::ID], true)['a']);
    }

    public function test_values_put_before_start_are_kept(): void
    {
        $session = new Session('sid', $this->handler, self::ID);
        $session->put('early', 1);
        $session->start();
        $session->save();

        $this->assertSame(1, $this->start()->get('early'));
    }

    public function test_parallel_requests_do_not_lose_each_others_changes(): void
    {
        $session = $this->start();
        $session->put('cart', [1]);
        $session->put('old', 1);
        $session->save();

        $slow = $this->start();
        $fast = $this->start();
        $fast->put('cart', [1, 2]);
        $fast->forget('old');
        $fast->save();
        $slow->put('answer', 42);
        $slow->save();

        $this->assertSame([1, 2], $slow->get('cart'), 'the saved session has the merged data');
        $session = $this->start();
        $this->assertSame([1, 2], $session->get('cart'));
        $this->assertSame(42, $session->get('answer'));
        $this->assertNull($session->get('old'));
    }

    public function test_a_slow_request_does_not_bring_back_a_login_that_was_flushed(): void
    {
        $session = $this->start();
        $session->put('login', 7);
        $session->save();

        $slow = $this->start();
        $logout = $this->start();
        $logout->flush();
        $logout->save();
        $slow->put('answer', 42);
        $slow->save();

        $this->assertNull($this->start()->get('login'));
    }

    public function test_saving_twice_does_not_undo_another_request(): void
    {
        $a = $this->start();
        $a->put('x', 1);
        $a->save();

        $b = $this->start();
        $b->put('x', 2);
        $b->save();
        $a->save();

        $this->assertSame(2, $this->start()->get('x'));
    }

    public function test_an_unreadable_session_is_not_overwritten(): void
    {
        $this->handler->data[self::ID] = 'garbage';

        $session = @$this->start();
        $this->assertSame(4, $this->handler->reads);
        $this->assertNull($session->get('login'));
        $session->put('a', 1);
        $session->save();

        $this->assertSame('garbage', $this->handler->data[self::ID]);
        $this->assertFalse($session->isStarted());
    }

    public function test_a_session_that_is_unreadable_for_a_moment_is_read_again(): void
    {
        $this->handler->data[self::ID] = \serialize(['login' => 7]);
        $this->handler->nextReads = ['garbage', \serialize('not an array')];

        $session = @$this->start();

        $this->assertSame(3, $this->handler->reads);
        $this->assertSame(7, $session->get('login'));
        $session->put('a', 1);
        $session->save();
        $this->assertSame(7, $this->start()->get('login'));
    }

    public function test_a_request_that_started_without_its_data_never_writes(): void
    {
        $this->handler->data[self::ID] = 'garbage';
        $session = @$this->start();
        $session->flush();
        $this->handler->data[self::ID] = $stored = \serialize(['_token' => 'kept', 'login' => 7]);
        $session->put('_token', 'new');
        $session->save();

        $this->assertSame($stored, $this->handler->data[self::ID]);
    }

    public function test_nothing_is_written_when_the_session_becomes_unreadable_before_save(): void
    {
        $session = $this->start();
        $session->put('a', 1);
        $this->handler->data[self::ID] = 'garbage';
        @$session->save();

        $this->assertSame('garbage', $this->handler->data[self::ID]);
        $this->assertSame(0, $this->handler->writes);
    }

    public function test_an_invalid_id_from_the_cookie_is_replaced(): void
    {
        foreach (['', '.', '../../.env', 'abc', "a\0b"] as $id) {
            $session = new Session('sid', $this->handler, $id);
            $this->assertTrue($session->isValidId($session->getId()), \json_encode($id));
        }
    }

    public function test_flash_with_a_dotted_key(): void
    {
        $session = $this->start();
        $session->flash('form.status', 'Saved');

        $this->assertSame('Saved', $this->nextRequest($session)->get('form.status'));
    }

    public function test_flash_wins_over_a_stored_value_with_the_same_key(): void
    {
        $session = $this->start();
        $session->put('status', 'old');
        $session->flash('status', 'new');

        $this->assertSame('new', $this->nextRequest($session)->get('status'));
    }

    public function test_pull_returns_a_flashed_value(): void
    {
        $session = $this->start();
        $session->flash('success', 'Saved');
        $session = $this->nextRequest($session);

        $this->assertSame('Saved', $session->pull('success'));
        $this->assertNull($session->get('success'));
    }

    public function test_forget_deletes_a_flashed_value(): void
    {
        $session = $this->start();
        $session->flash('success', 'Saved');
        $session = $this->nextRequest($session);
        $session->forget('success');

        $this->assertFalse($session->has('success'));
    }

    public function test_get_errors_before_start_and_after_flush(): void
    {
        $this->assertSame([], @(new Session('sid', $this->handler))->getErrors());

        $session = $this->start();
        $session->flush();
        $this->assertSame([], @$session->getErrors());
    }

    public function test_a_value_json_cannot_encode_does_not_erase_the_session(): void
    {
        $session = $this->start(serialization: 'json');
        $session->put('login', 7);
        $session->save();

        $session = $this->start(serialization: 'json');
        $session->put('name', "\xff");
        try {
            $session->save();
        } catch (\JsonException) {
            // Refusing to save is fine; losing the login is not.
        }

        $this->assertSame(7, $this->start(serialization: 'json')->get('login'));
    }

    /* ---------------- flash and stored values with the same key ---------------- */

    public function test_a_value_put_after_the_flash_wins(): void
    {
        $session = $this->start();
        $session->flash('status', ['a' => 'flashed']);
        $session = $this->nextRequest($session);
        $session->put('status', 'stored');

        $this->assertSame('stored', $session->get('status'));
        $this->assertSame('stored', $this->nextRequest($session)->get('status'));
    }

    public function test_pull_evaluates_a_closure_default(): void
    {
        $this->assertSame('computed', $this->start()->pull('missing', static fn () => 'computed'));
    }

    /* ---------------- changing the id ---------------- */

    public function test_regenerate_moves_the_data_to_a_new_id(): void
    {
        $session = $this->start();
        $session->put('cart', [1]);
        $session = $this->nextRequest($session);
        $token = $session->token();

        $first = $session->regenerate();
        $id = $session->regenerate();
        $this->assertTrue($session->isValidId($id));
        $this->assertSame($id, $session->getId());
        $this->assertNotSame($token, $session->token());
        $this->assertArrayHasKey(self::ID, $this->handler->data, 'kept until the data is saved');

        $session->save();
        $this->assertSame([$id], \array_keys($this->handler->data));
        $this->assertNotSame($first, $id);
        $this->assertSame([1], $this->start($id)->get('cart'));
    }

    public function test_invalidate_deletes_the_data_and_changes_the_id(): void
    {
        $session = $this->start();
        $session->put('login', 7);
        $session = $this->nextRequest($session);
        $id = $session->invalidate();
        $session->flash('status', 'bye');
        $session->save();

        $this->assertNotSame(self::ID, $id);
        $this->assertSame([$id], \array_keys($this->handler->data));
        $session = $this->start($id);
        $this->assertNull($session->get('login'));
        $this->assertSame('bye', $session->get('status'));
    }

    public function test_the_old_session_is_kept_when_the_new_one_cannot_be_saved(): void
    {
        $session = $this->start();
        $session->put('cart', [1]);
        $session = $this->nextRequest($session);
        $session->regenerate();
        $session->put('closure', static fn () => 1);

        try {
            $session->save();
            $this->fail('A closure cannot be saved.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Closure', $e->getMessage());
        }

        $this->assertSame([1], $this->start()->get('cart'));
    }

    public function test_regenerate_does_not_delete_a_session_that_was_not_read(): void
    {
        $this->handler->data[self::ID] = \serialize(['cart' => [1]]);
        $session = new Session('sid', $this->handler, self::ID);
        $session->regenerate();
        $session->save();
        $this->assertArrayHasKey(self::ID, $this->handler->data);

        $this->handler->data[self::ID] = 'garbage';
        $session = @$this->start();
        $id = $session->regenerate();
        $session->put('login', 7);
        $session->save();
        $this->assertSame('garbage', $this->handler->data[self::ID]);
        $this->assertSame(7, $this->start($id)->get('login'));
    }

    public function test_a_slow_request_does_not_bring_back_a_session_that_was_deleted(): void
    {
        $session = $this->start();
        $session->put('login', 7);
        $session->save();

        $slow = $this->start();
        $logout = $this->start();
        $logout->invalidate();
        $logout->save();
        $slow->put('answer', 42);
        $slow->save();

        $this->assertTrue($slow->isDestroyed());
        $this->assertFalse($logout->isDestroyed());
        $this->assertArrayNotHasKey(self::ID, $this->handler->data);
    }

    public function test_a_handler_without_touch_gets_the_unchanged_payload_again(): void
    {
        $this->nextRequest($this->start())->save();
        $writes = $this->handler->writes;
        $this->start()->save();

        $this->assertSame($writes + 1, $this->handler->writes);
    }

    public function test_previous_url_when_the_current_one_is_not_recorded(): void
    {
        $session = $this->start();
        $session->setCurrentUrl('/list');
        $session->setCurrentUrl('/form');
        $this->assertSame('/list', $session->getPreviousUrl());

        $session = $this->nextRequest($session);
        $this->assertSame('/form', $session->getPreviousUrl());
        $this->assertSame('/list', $session->getPreviousUrl(2));
        $this->assertNull($session->getPreviousUrl(3));
    }

    public function test_a_write_that_fails_keeps_the_old_session_and_reports_it(): void
    {
        $handler = new class extends ArraySessionHandler {
            public bool $fails = false;

            public function write(string $sessionId, string $data): bool
            {
                return !$this->fails && parent::write($sessionId, $data);
            }
        };
        $session = new Session('sid', $handler, self::ID);
        $session->start();
        $session->save();

        $handler->fails = true;
        $session = new Session('sid', $handler, self::ID);
        $session->start();
        $session->regenerate();
        $session->save();

        $this->assertTrue($session->isDestroyed());
        $this->assertArrayHasKey(self::ID, $handler->data);
    }
}
