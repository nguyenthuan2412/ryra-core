<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use AsyncMongo\BSON\ObjectId;
use AsyncMongo\BSON\UTCDateTime;
use Ryra\Core\MongoDB\Collection;
use Ryra\Core\MongoDB\DB;
use Ryra\Core\MongoDB\Exceptions\ModelNotFoundException;
use Ryra\Core\MongoDB\Tests\Fixtures\FillableModel;
use Ryra\Core\MongoDB\Tests\Fixtures\StrictFalseModel;
use Ryra\Core\MongoDB\Tests\Fixtures\TimestampsModel;
use Ryra\Core\MongoDB\Tests\Fixtures\User;
use Ryra\Core\MongoDB\Validation\ValidationException;

class MongoModelTest extends MongoTestCase
{
    private function captureValidation(callable $callback): ValidationException
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return $exception;
        }

        $this->fail('Expected ValidationException was not thrown.');
    }

    public function test_create_inserts_document_with_defaults_timestamps_and_id(): void
    {
        $this->requireMongo();

        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'age' => '30',
            'secret' => 's3cret',
            'tags' => ['php'],
        ]);

        $this->assertTrue($user->exists());
        $this->assertInstanceOf(ObjectId::class, $user->getKey());
        $this->assertSame(30, $user->getAttribute('age'));
        $this->assertTrue($user->getAttribute('active'));
        $this->assertSame('user', $user->getAttribute('role'));
        $this->assertSame(['php'], $user->getAttribute('tags'));
        $this->assertInstanceOf(\DateTimeInterface::class, $user->getAttribute('created_at'));
        $this->assertInstanceOf(\DateTimeInterface::class, $user->getAttribute('updated_at'));
        $this->assertArrayNotHasKey('secret', $user->toArray());
        $this->assertStringNotContainsString('s3cret', $user->toJson());

        $rows = $this->docs('users');
        $this->assertCount(1, $rows);
        $this->assertInstanceOf(ObjectId::class, $rows[0]['_id']);
        $this->assertSame((string) $user->getKey(), (string) $rows[0]['_id']);
        $this->assertSame(30, $rows[0]['age']);
        $this->assertTrue($rows[0]['active']);
        $this->assertSame('user', $rows[0]['role']);
        $this->assertSame('s3cret', $rows[0]['secret']);
        $this->assertInstanceOf(UTCDateTime::class, $rows[0]['created_at']);
        $this->assertInstanceOf(UTCDateTime::class, $rows[0]['updated_at']);
    }

    public function test_validation_failure_does_not_insert(): void
    {
        $this->requireMongo();

        $exception = $this->captureValidation(fn () => User::create(['name' => 'A']));

        $this->assertArrayHasKey('name', $exception->errors());
        $this->assertArrayHasKey('email', $exception->errors());
        $this->assertCount(0, $this->docs('users'));
    }

    public function test_find_first_all_and_not_found(): void
    {
        $this->requireMongo();

        $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'age' => 30]);
        $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'age' => 20]);

        $found = User::find($alice->getKey());
        $this->assertInstanceOf(User::class, $found);
        $this->assertSame((string) $alice->getKey(), (string) $found->getKey());

        $foundByString = User::find((string) $bob->getKey());
        $this->assertInstanceOf(User::class, $foundByString);
        $this->assertSame('Bob', $foundByString->getAttribute('name'));

        $this->assertInstanceOf(User::class, User::first());
        $this->assertInstanceOf(User::class, User::query()->where('email', 'bob@example.com')->first());
        $this->assertInstanceOf(User::class, User::firstOrFail());

        $all = User::all();
        $this->assertInstanceOf(Collection::class, $all);
        $this->assertCount(2, $all);

        $this->expectException(ModelNotFoundException::class);
        User::findOrFail(new ObjectId());
    }

    public function test_first_or_fail_throws_when_missing(): void
    {
        $this->requireMongo();

        $this->expectException(ModelNotFoundException::class);
        User::query()->where('email', 'missing@example.com')->firstOrFail();
    }

    public function test_save_updates_dirty_fields_and_rejects_immutable_id(): void
    {
        $this->requireMongo();

        $user = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'age' => 30]);
        $updatedBefore = $user->getAttribute('updated_at');

        usleep(20_000);
        $user->age = 31;
        $this->assertTrue($user->isDirty('age'));
        $this->assertTrue($user->save());
        $this->assertFalse($user->isDirty());

        $reloaded = User::find($user->getKey());
        $this->assertSame(31, $reloaded->getAttribute('age'));
        $this->assertTrue($reloaded->getAttribute('updated_at') > $updatedBefore);

        $user->_id = new ObjectId();
        $exception = $this->captureValidation(fn () => $user->save());
        $this->assertArrayHasKey('_id', $exception->errors());
    }

    public function test_delete_fresh_and_refresh(): void
    {
        $this->requireMongo();

        $user = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'age' => 30]);

        $fresh = $user->fresh();
        $this->assertInstanceOf(User::class, $fresh);
        $this->assertSame((string) $user->getKey(), (string) $fresh->getKey());

        $user->age = 99;
        $user->refresh();
        $this->assertSame(30, $user->getAttribute('age'));

        $this->assertTrue($user->delete());
        $this->assertFalse($user->exists());
        $this->assertNull($user->fresh());
        $this->assertFalse($user->delete());
        $this->assertCount(0, $this->docs('users'));
    }

    public function test_fillable_hidden_mutator_accessor_and_appends(): void
    {
        $this->requireMongo();

        $model = FillableModel::create([
            'name' => 'Ann',
            'age' => 30,
            'password' => 'ignored',
        ]);

        $this->assertSame('Ann', $model->getAttribute('name'));
        $this->assertNull($model->getAttribute('age'));
        $this->assertNull($model->getAttribute('password'));

        $model->password = 'secret';
        $model->save();

        $this->assertSame('hashed:secret', $model->getAttribute('password'));
        $this->assertArrayNotHasKey('password', $model->toArray());
        $this->assertSame('User:Ann', $model->toArray()['display_name']);

        $rows = $this->docs('fillable_docs');
        $this->assertCount(1, $rows);
        $this->assertSame('hashed:secret', $rows[0]['password']);
        $this->assertArrayNotHasKey('age', $rows[0]);

        $reloaded = FillableModel::find($model->getKey());
        $this->assertSame('hashed:secret', $reloaded->getAttribute('password'));
        $this->assertSame('User:Ann', $reloaded->toArray()['display_name']);
    }

    public function test_bulk_insert_validates_all_documents_before_any_write(): void
    {
        $this->requireMongo();

        $inserted = User::insert([
            ['name' => 'Alice', 'email' => 'alice@example.com', 'age' => 30],
            ['name' => 'Bob', 'email' => 'bob@example.com', 'age' => 20],
        ]);

        $this->assertSame(2, $inserted);
        $this->assertCount(2, $this->docs('users'));
        $this->assertTrue($this->docs('users')[0]['active']);

        $this->captureValidation(fn () => User::insert([
            ['name' => 'Carol', 'email' => 'carol@example.com', 'age' => 40],
            ['name' => 'Dave'],
        ]));

        $this->assertCount(2, $this->docs('users'));
        $this->assertSame(0, User::insert([]));
    }

    public function test_first_or_create_update_or_create_and_destroy(): void
    {
        $this->requireMongo();

        $first = User::firstOrCreate(['email' => 'x@example.com'], ['name' => 'X', 'age' => 20]);
        $this->assertTrue($first->exists());
        $this->assertSame(1, User::count());

        $again = User::firstOrCreate(['email' => 'x@example.com'], ['name' => 'Other']);
        $this->assertSame((string) $first->getKey(), (string) $again->getKey());
        $this->assertSame(1, User::count());

        $updated = User::updateOrCreate(['email' => 'x@example.com'], ['age' => 21]);
        $this->assertSame(21, $updated->getAttribute('age'));
        $this->assertSame(1, User::count());

        $second = User::create(['name' => 'Y', 'email' => 'y@example.com']);
        $this->assertSame(2, User::destroy([$first->getKey(), $second->getKey()]));
        $this->assertSame(0, User::count());
    }

    public function test_strict_false_model_persists_unknown_fields(): void
    {
        $this->requireMongo();

        $model = StrictFalseModel::create(['name' => 'Flex', 'extra' => 'kept']);
        $rows = $this->docs('flex_docs');

        $this->assertCount(1, $rows);
        $this->assertSame('kept', $rows[0]['extra']);

        $reloaded = StrictFalseModel::find($model->getKey());
        $this->assertSame('kept', $reloaded->getAttribute('extra'));

        $model->extra = 'changed';
        $model->save();
        $this->assertSame('changed', $this->docs('flex_docs')[0]['extra']);
    }

    public function test_timestamps_model_auto_adds_timestamp_fields(): void
    {
        $this->requireMongo();

        $model = TimestampsModel::create(['name' => 'Timed']);
        $before = $this->docs('timed_docs')[0];

        $this->assertArrayHasKey('created_at', $before);
        $this->assertArrayHasKey('updated_at', $before);
        $this->assertInstanceOf(UTCDateTime::class, $before['created_at']);

        usleep(20_000);
        $model->name = 'Timed 2';
        $model->save();
        $after = $this->docs('timed_docs')[0];

        $this->assertSame(
            $before['created_at']->toDateTime()->format('U.v'),
            $after['created_at']->toDateTime()->format('U.v'),
        );
        $this->assertGreaterThan(
            (float) $before['updated_at']->toDateTime()->format('U.v'),
            (float) $after['updated_at']->toDateTime()->format('U.v'),
        );
    }

    public function test_create_indexes(): void
    {
        $this->requireMongo();

        User::createIndexes();
        $names = iterator_to_array(DB::connection()->collection('users')->listIndexNames());

        $this->assertContains('_id_', $names);
        $this->assertContains('email_1', $names);
        $this->assertContains('age_1', $names);
    }

    public function test_model_hydration_serialization_array_access_and_iteration(): void
    {
        $id = new ObjectId();

        $user = User::newFromBuilder([
            '_id' => $id,
            'name' => 'Bob',
            'age' => '25',
            'tags' => ['a'],
            'secret' => 'hide',
        ]);

        $this->assertTrue($user->exists());
        $this->assertSame($id, $user->getKey());
        $this->assertSame(25, $user->getAttribute('age'));
        $this->assertSame('Bob', $user->name);
        $this->assertSame('Bob', $user['name']);
        $this->assertTrue(isset($user['age']));

        $array = $user->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('secret', $array);
        $this->assertSame($array, $user->jsonSerialize());

        $user['age'] = 26;
        $this->assertSame(26, $user->getAttribute('age'));
        $this->assertTrue($user->isDirty('age'));

        $iterated = [];
        foreach ($user as $key => $value) {
            $iterated[$key] = $value;
        }

        $this->assertArrayHasKey('name', $iterated);
        $this->assertSame('Bob', $iterated['name']);

        $user->syncOriginal();
        $this->assertFalse($user->isDirty('age'));
    }
}
