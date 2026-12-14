<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\ModelNotFoundException;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Tests\Fixtures\CastedModel;
use Ryra\Core\Database\Tests\Fixtures\Post;
use Ryra\Core\Database\Tests\Fixtures\Status;
use Ryra\Core\Database\Tests\Fixtures\User;

class ModelTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        DB::statement(
            'CREATE TABLE users ('
            .'id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, password TEXT, '
            .'is_active INTEGER DEFAULT 1, score INTEGER DEFAULT 0, settings TEXT, '
            .'joined_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)'
        );
        DB::statement(
            'CREATE TABLE posts ('
            .'id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, title TEXT, body TEXT, '
            .'created_at TEXT, updated_at TEXT)'
        );
        DB::statement('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, bio TEXT)');
        DB::statement('CREATE TABLE roles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        DB::statement('CREATE TABLE role_user (user_id INTEGER, role_id INTEGER, created_at TEXT)');
        DB::statement(
            'CREATE TABLE comments ('
            .'id INTEGER PRIMARY KEY AUTOINCREMENT, commentable_id INTEGER, commentable_type TEXT, body TEXT)'
        );
        DB::statement(
            'CREATE TABLE casted_models ('
            .'id INTEGER PRIMARY KEY AUTOINCREMENT, flag INTEGER, payload TEXT, meta TEXT, '
            .'status TEXT, amount TEXT, happened_at TEXT)'
        );
    }

    protected function tearDown(): void
    {
        User::flushGlobalScopes();
        CastedModel::flushGlobalScopes();

        parent::tearDown();
    }

    public function test_metadata_and_table_names(): void
    {
        $this->assertSame('users', User::metadata()->table);
        $this->assertSame('users', (new User())->getTable());
        $this->assertSame('id', User::getKeyName());
        $this->assertNull(User::getConnectionName());
        $this->assertInstanceOf(Model::class, new User());
    }

    public function test_fill_respects_fillable_and_applies_mutator(): void
    {
        $user = new User();
        $user->fill([
            'name' => 'Alice',
            'password' => 'secret',
            'not_allowed' => 'x',
        ]);

        $this->assertSame('Alice', $user->name);
        $this->assertSame('hashed:secret', $user->getAttributes()['password']);
        $this->assertFalse($user->hasAttribute('not_allowed'));
    }

    public function test_force_fill_bypasses_fillable(): void
    {
        $user = new User();
        $user->forceFill(['not_allowed' => 'x']);

        $this->assertSame('x', $user->getAttributes()['not_allowed']);
    }

    public function test_casts_and_cast_roundtrip(): void
    {
        $model = new CastedModel();
        $model->fill([
            'flag' => 1,
            'payload' => ['a' => 1],
            'meta' => ['k' => 'v'],
            'status' => Status::Published,
            'amount' => 'abc',
            'happened_at' => new DateTimeImmutable('2024-01-02 03:04:05'),
        ]);

        $raw = $model->getAttributes();

        $this->assertSame(1, $raw['flag']);
        $this->assertSame('{"a":1}', $raw['payload']);
        $this->assertSame('{"k":"v"}', $raw['meta']);
        $this->assertSame('published', $raw['status']);
        $this->assertSame('stored:abc', $raw['amount']);
        $this->assertSame('2024-01-02 03:04:05', $raw['happened_at']);

        $this->assertTrue($model->flag);
        $this->assertSame(['a' => 1], $model->payload);
        $this->assertInstanceOf(\stdClass::class, $model->meta);
        $this->assertSame('v', $model->meta->k);
        $this->assertSame(Status::Published, $model->status);
        $this->assertSame('abc', $model->amount);
        $this->assertInstanceOf(DateTimeImmutable::class, $model->happened_at);
    }

    public function test_casted_model_persists_and_loads(): void
    {
        $model = CastedModel::create([
            'flag' => true,
            'payload' => ['x' => 1],
            'meta' => ['y' => 2],
            'status' => Status::Draft,
            'amount' => 'hello',
            'happened_at' => new DateTimeImmutable('2024-02-03 04:05:06'),
        ]);

        $this->assertTrue($model->exists());
        $this->assertNotNull($model->getKey());

        $found = CastedModel::find($model->getKey());

        $this->assertInstanceOf(CastedModel::class, $found);
        $this->assertTrue($found->flag);
        $this->assertSame(['x' => 1], $found->payload);
        $this->assertSame(Status::Draft, $found->status);
        $this->assertSame('hello', $found->amount);
        $this->assertInstanceOf(DateTimeImmutable::class, $found->happened_at);
    }

    public function test_attribute_access_helpers_and_array_interface(): void
    {
        $user = new User(['name' => 'Alice', 'email' => 'a@x.com']);

        $this->assertTrue($user->hasAttribute('name'));
        $this->assertSame('Alice', $user->getAttribute('name'));
        $this->assertSame('Alice', $user->name);
        $this->assertSame('Alice', $user['name']);
        $this->assertTrue(isset($user['name']));
        $this->assertTrue(isset($user->name));

        $user['name'] = 'Bob';
        $this->assertSame('Bob', $user->name);

        $user->email = 'b@x.com';
        $this->assertSame('b@x.com', $user->email);

        unset($user['email']);
        $this->assertFalse($user->hasAttribute('email'));

        $user->removeAttribute('name');
        $this->assertFalse($user->hasAttribute('name'));
    }

    public function test_iteration_yields_cast_attributes(): void
    {
        $user = new User(['name' => 'Alice', 'is_active' => 1, 'settings' => ['a' => 1]]);

        $values = iterator_to_array($user);

        $this->assertSame('Alice', $values['name']);
        $this->assertTrue($values['is_active']);
        $this->assertSame(['a' => 1], $values['settings']);
        $this->assertArrayNotHasKey('display_name', $values);
    }

    public function test_original_dirty_and_sync(): void
    {
        $user = new User(['name' => 'Alice']);
        $user->syncOriginal();

        $this->assertFalse($user->isDirty());
        $this->assertTrue($user->isClean());
        $this->assertSame('Alice', $user->getOriginal('name'));
        $this->assertSame(['name' => 'Alice'], $user->getOriginal());

        $user->name = 'Bob';

        $this->assertTrue($user->isDirty());
        $this->assertTrue($user->isDirty('name'));
        $this->assertFalse($user->isClean('name'));
        $this->assertSame(['name' => 'Bob'], $user->getDirty());

        $user->syncOriginal();
        $this->assertFalse($user->isDirty());
    }

    public function test_save_inserts_and_sets_timestamps_and_exists(): void
    {
        $user = User::create(['name' => 'Alice', 'email' => 'a@x.com']);

        $this->assertTrue($user->exists());
        $this->assertNotNull($user->getKey());
        $this->assertNotNull($user->created_at);
        $this->assertNotNull($user->updated_at);
        $this->assertSame(1, User::count());

        $user->name = 'Alice 2';
        $this->assertTrue($user->save());
        $this->assertFalse($user->isDirty());
        $this->assertSame('Alice 2', User::find($user->getKey())->name);
    }

    public function test_save_update_without_dirty_returns_true(): void
    {
        $user = User::create(['name' => 'Alice']);
        $user->syncOriginal();

        $this->assertTrue($user->save());
    }

    public function test_save_returns_false_when_primary_key_is_missing_on_update(): void
    {
        $user = new User(['name' => 'Broken']);
        $reflection = new \ReflectionProperty(Model::class, 'exists');
        $reflection->setAccessible(true);
        $reflection->setValue($user, true);

        $this->assertFalse($user->save());
    }

    public function test_find_all_first_and_fail_variants(): void
    {
        $a = User::create(['name' => 'Alice', 'score' => 10]);
        $b = User::create(['name' => 'Bob', 'score' => 20]);

        $this->assertSame(2, User::all()->count());
        $this->assertSame('Alice', User::find($a->getKey())->name);
        $this->assertNull(User::find(999));
        $this->assertSame('Alice', User::first()->name);
        $this->assertInstanceOf(User::class, User::findOrFail($a->getKey()));
        $this->assertInstanceOf(User::class, User::firstOrFail());

        $this->expectException(ModelNotFoundException::class);
        User::findOrFail(999);
    }

    public function test_first_or_create_and_update_or_create(): void
    {
        $first = User::firstOrCreate(['email' => 'a@x.com'], ['name' => 'Alice']);
        $again = User::firstOrCreate(['email' => 'a@x.com'], ['name' => 'Other']);

        $this->assertSame($first->getKey(), $again->getKey());
        $this->assertSame('Alice', $again->name);

        $updated = User::updateOrCreate(['email' => 'a@x.com'], ['name' => 'Alice 2']);
        $this->assertSame($first->getKey(), $updated->getKey());
        $this->assertSame('Alice 2', User::find($first->getKey())->name);

        $created = User::updateOrCreate(['email' => 'b@x.com'], ['name' => 'Bob']);
        $this->assertSame('Bob', $created->name);
        $this->assertSame(2, User::count());
    }

    public function test_refresh_and_fresh(): void
    {
        $user = User::create(['name' => 'Alice']);
        $this->assertSame($user->getKey(), $user->fresh()->getKey());
        $this->assertNull((new User())->fresh());

        DB::table('users')->where('id', $user->getKey())->update(['name' => 'Updated']);

        $this->assertSame('Alice', $user->name);
        $user->refresh();
        $this->assertSame('Updated', $user->name);
    }

    public function test_destroy_with_soft_deletes(): void
    {
        $a = User::create(['name' => 'A']);
        $b = User::create(['name' => 'B']);
        $c = User::create(['name' => 'C']);

        $this->assertSame(2, User::destroy([$a->getKey(), $b->getKey()]));

        $this->assertSame(1, User::count());
        $this->assertSame(3, User::withTrashed()->count());
        $this->assertSame(2, User::onlyTrashed()->count());
        $this->assertNotNull(User::withTrashed()->find($c->getKey()));
    }

    public function test_soft_delete_restore_and_force_delete(): void
    {
        $user = User::create(['name' => 'Alice']);

        $this->assertTrue($user->delete());
        $this->assertTrue($user->exists());
        $this->assertTrue($user->trashed());
        $this->assertNull(User::find($user->getKey()));
        $this->assertSame('deleted_at', $user->getDeletedAtColumn());

        $this->assertTrue($user->restore());
        $this->assertFalse($user->trashed());
        $this->assertNotNull(User::find($user->getKey()));

        $this->assertTrue($user->delete());
        $this->assertTrue($user->forceDelete());
        $this->assertFalse($user->exists());
        $this->assertNull(User::withTrashed()->find($user->getKey()));
    }

    public function test_delete_unsaved_model_returns_false(): void
    {
        $this->assertFalse((new User(['name' => 'X']))->delete());
    }

    public function test_restore_without_soft_deletes_returns_false(): void
    {
        $casted = CastedModel::create(['flag' => true]);

        $this->assertFalse($casted->restore());
    }

    public function test_serialization_hidden_appends_visible(): void
    {
        $user = new User([
            'name' => 'Alice',
            'email' => 'a@x.com',
            'password' => 'secret',
            'settings' => ['a' => 1],
        ]);

        $array = $user->toArray();

        $this->assertSame('Alice', $array['name']);
        $this->assertSame('a@x.com', $array['email']);
        $this->assertSame(['a' => 1], $array['settings']);
        $this->assertArrayNotHasKey('password', $array);
        $this->assertSame('User:Alice', $array['display_name']);

        $user->makeVisible('password');
        $this->assertArrayHasKey('password', $user->toArray());

        $user->setVisible([]);
        $user->makeHidden('email');
        $this->assertArrayNotHasKey('email', $user->toArray());

        $user->setHidden(['name']);
        $this->assertArrayNotHasKey('name', $user->toArray());

        $user->setVisible(['name']);
        $array = $user->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('email', $array);

        $this->assertSame($array, $user->jsonSerialize());
        $this->assertStringContainsString('"name":"Alice"', $user->toJson());
    }

    public function test_global_scopes_and_local_scopes(): void
    {
        User::create(['name' => 'Alice', 'score' => 10, 'is_active' => 1]);
        User::create(['name' => 'Bob', 'score' => 20, 'is_active' => 0]);
        User::create(['name' => 'Carol', 'score' => 30, 'is_active' => 1]);

        User::addGlobalScope('high_score', static function (Builder $query): void {
            $query->where('score', '>=', 20);
        });

        $this->assertTrue(User::hasGlobalScope('high_score'));
        $this->assertNotNull(User::getGlobalScope('high_score'));
        $this->assertCount(1, User::getGlobalScopes());
        $this->assertSame(2, User::all()->count());
        $this->assertSame(3, User::query()->withoutGlobalScope('high_score')->count());
        $this->assertSame(3, User::query()->withoutGlobalScopes()->count());

        User::removeGlobalScope('high_score');
        $this->assertFalse(User::hasGlobalScope('high_score'));
        $this->assertSame(3, User::all()->count());

        User::addGlobalScope('active', static function (Builder $query): void {
            $query->where('is_active', 1);
        });
        $this->assertSame(2, User::all()->count());
        User::flushGlobalScopes();
        $this->assertSame([], User::getGlobalScopes());
        $this->assertSame(3, User::all()->count());

        $this->assertSame(2, User::active()->count());
    }

    public function test_query_delegation_via_call_and_call_static(): void
    {
        User::create(['name' => 'Alice']);

        $this->assertSame(1, User::where('name', 'Alice')->count());
        $this->assertSame('Alice', User::first()->name);

        $user = new User();
        $this->assertSame(1, $user->newQuery()->count());
    }

    public function test_metadata_cache_and_flush_metadata(): void
    {
        $meta = User::metadata();
        $this->assertSame($meta, User::metadata());

        User::flushMetadata();
        $fresh = User::metadata();

        $this->assertNotSame($meta, $fresh);
        $this->assertSame('users', $fresh->table);
    }

    public function test_scope_objects_are_applied(): void
    {
        User::create(['name' => 'Alice', 'is_active' => 1, 'score' => 10]);
        User::create(['name' => 'Bob', 'is_active' => 0, 'score' => 20]);
        User::create(['name' => 'Carol', 'is_active' => 1, 'score' => 30]);

        $scope = new class implements \Ryra\Core\Database\Scopes\Scope {
            public function apply(Builder $builder, Model $model): void
            {
                $builder->where('is_active', 1);
            }
        };

        User::addGlobalScope('active_scope', $scope);

        $this->assertSame($scope, User::getGlobalScope('active_scope'));
        $this->assertSame(2, User::all()->count());
        $this->assertSame(3, User::query()->withoutGlobalScope('active_scope')->count());

        User::addGlobalScope('score_scope', static function (Builder $query): void {
            $query->where('score', '>=', 20);
        });
        $this->assertSame(2, User::query()->withoutGlobalScopes(['score_scope'])->count());
    }
}
