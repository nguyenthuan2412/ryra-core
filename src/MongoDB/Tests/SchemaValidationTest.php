<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use AsyncMongo\BSON\ObjectId;
use AsyncMongo\BSON\UTCDateTime;
use stdClass;
use Ryra\Core\MongoDB\Tests\Fixtures\StrictFalseModel;
use Ryra\Core\MongoDB\Tests\Fixtures\User;
use Ryra\Core\MongoDB\Tests\Fixtures\ValidatedModel;
use Ryra\Core\MongoDB\Validation\ValidationException;
use Ryra\Core\MongoDB\Validation\Validator;

class SchemaValidationTest extends MongoTestCase
{
    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function userData(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'age' => 30,
            'active' => true,
            'role' => 'admin',
            'tags' => ['php', 'mongo'],
            'address' => ['city' => 'Hanoi', 'zip' => '10000'],
            'meta' => ['score' => 9.5, 'note' => 'hello'],
        ], $overrides);
    }

    private function capture(callable $callback): ValidationException
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return $exception;
        }

        $this->fail('Expected ValidationException was not thrown.');
    }

    public function test_casts_types_applies_defaults_and_validates(): void
    {
        $user = new User([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'age' => '30',
            'active' => 'true',
            'role' => 'admin',
            'tags' => ['php'],
            'address' => ['city' => 'Hanoi', 'zip' => '10000'],
            'meta' => ['score' => '9.5'],
        ]);

        $this->assertSame(30, $user->getAttribute('age'));
        $this->assertTrue($user->getAttribute('active'));
        $this->assertSame('admin', $user->getAttribute('role'));
        $this->assertSame(9.5, $user->getAttribute('meta')['score']);
        $this->assertTrue($user->validate());

        $defaults = new User(['name' => 'Bob', 'email' => 'bob@example.com']);
        $this->assertTrue($defaults->getAttribute('active'));
        $this->assertSame('user', $defaults->getAttribute('role'));
        $this->assertSame([], $defaults->getAttribute('tags'));
        $this->assertTrue($defaults->validate());
    }

    public function test_required_fields_and_validation_exception_helpers(): void
    {
        $user = new User([]);
        $this->assertFalse($user->validate());
        $this->assertFalse($user->isValid());
        $this->assertArrayHasKey('name', $user->validationErrors());
        $this->assertArrayHasKey('email', $user->validationErrors());

        $exception = $this->capture(fn () => $user->validateOrFail());
        $this->assertArrayHasKey('name', $exception->errors());
        $this->assertArrayHasKey('email', $exception->getErrors());
        $this->assertNotEmpty($exception->errorsFor('name'));
        $this->assertNotNull($exception->firstError('name'));
        $this->assertNotNull($exception->firstError());
        $this->assertStringContainsString('Validation failed', $exception->getMessage());

        $emptyName = new User(['name' => '', 'email' => 'a@example.com']);
        $this->assertFalse($emptyName->validate());
        $this->assertArrayHasKey('name', $emptyName->validationErrors());
    }

    public function test_type_validation_failures(): void
    {
        $user = new User($this->userData([
            'age' => 'not-a-number',
            'active' => 'maybe',
            'tags' => 'not-an-array',
            'address' => 'Hanoi',
            'meta' => ['score' => 'not-a-float'],
        ]));

        $this->assertFalse($user->validate());
        $errors = $user->validationErrors();

        $this->assertArrayHasKey('age', $errors);
        $this->assertArrayHasKey('active', $errors);
        $this->assertArrayHasKey('tags', $errors);
        $this->assertArrayHasKey('address', $errors);
        $this->assertArrayHasKey('meta.score', $errors);
        $this->assertStringContainsString('must be of type', $errors['age'][0]);
    }

    public function test_min_max_length_enum_and_match_rules(): void
    {
        $user = new User($this->userData([
            'name' => 'A',
            'email' => 'not-an-email',
            'age' => -1,
            'role' => 'guest',
            'address' => ['city' => 'Hanoi', 'zip' => '123'],
            'meta' => ['score' => -1, 'note' => str_repeat('x', 101)],
        ]));

        $exception = $this->capture(fn () => $user->validateOrFail());
        $errors = $exception->errors();

        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('email', $errors);
        $this->assertArrayHasKey('age', $errors);
        $this->assertArrayHasKey('role', $errors);
        $this->assertArrayHasKey('address.zip', $errors);
        $this->assertArrayHasKey('meta.score', $errors);
        $this->assertArrayHasKey('meta.note', $errors);

        $tooLong = new User($this->userData(['name' => str_repeat('a', 51)]));
        $this->assertFalse($tooLong->validate());
        $this->assertArrayHasKey('name', $tooLong->validationErrors());

        $tooOld = new User($this->userData(['age' => 200]));
        $this->assertFalse($tooOld->validate());
        $this->assertArrayHasKey('age', $tooOld->validationErrors());
    }

    public function test_nested_objects_arrays_and_custom_validators(): void
    {
        $user = new User($this->userData([
            'address' => ['zip' => '10000'],
            'tags' => ['php', ['nested']],
        ]));

        $errors = $this->capture(fn () => $user->validateOrFail())->errors();
        $this->assertArrayHasKey('address.city', $errors);
        $this->assertArrayHasKey('tags.1', $errors);

        $validated = new ValidatedModel([
            'code' => 'BAD',
            'score' => -5,
            'items' => [],
            'unique_tags' => ['a', 'a'],
        ]);

        $this->assertFalse($validated->validate());
        $errors = $validated->validationErrors();
        $this->assertSame('Generated', $validated->getAttribute('name'));
        $this->assertSame('draft', $validated->getAttribute('status'));
        $this->assertContains('Code must start with OK-.', $errors['code']);
        $this->assertContains('Score cannot be negative.', $errors['score']);
        $this->assertContains('At least one item is required.', $errors['items']);
        $this->assertArrayHasKey('unique_tags', $errors);

        $valid = new ValidatedModel([
            'code' => 'OK-123',
            'score' => 50,
            'items' => [['title' => 'One']],
            'unique_tags' => ['a', 'b'],
            'nullable' => null,
        ]);
        $this->assertTrue($valid->validate());

        $nestedRequired = new ValidatedModel([
            'code' => 'OK-123',
            'items' => [['title' => '']],
        ]);
        $this->assertFalse($nestedRequired->validate());
        $this->assertArrayHasKey('items.0.title', $nestedRequired->validationErrors());
    }

    public function test_nullable_union_types(): void
    {
        $null = new ValidatedModel(['code' => 'OK-1', 'items' => [['title' => 'One']], 'nullable' => null]);
        $this->assertTrue($null->validate());

        $string = new ValidatedModel(['code' => 'OK-1', 'items' => [['title' => 'One']], 'nullable' => 'value']);
        $this->assertTrue($string->validate());

        $invalid = new ValidatedModel(['code' => 'OK-1', 'items' => [['title' => 'One']], 'nullable' => ['not-scalar']]);
        $this->assertFalse($invalid->validate());
        $this->assertArrayHasKey('nullable', $invalid->validationErrors());
    }

    public function test_strict_mode_filters_unknown_fields(): void
    {
        $strict = new User($this->userData(['unknown' => 'value']));
        $this->assertNull($strict->getAttribute('unknown'));
        $this->assertArrayNotHasKey('unknown', $strict->toArray());

        $flex = new StrictFalseModel(['name' => 'Flex', 'extra' => 'value']);
        $this->assertSame('value', $flex->getAttribute('extra'));
        $this->assertTrue($flex->validate());
        $this->assertArrayHasKey('extra', $flex->toArray());

        $payload = Validator::validateUpdate(['$set' => ['name' => 'Valid', 'unknown' => 'x']], User::metadata());
        $this->assertSame(['$set' => ['name' => 'Valid']], $payload);

        $flexPayload = Validator::validateUpdate(
            ['$set' => ['name' => 'Valid', 'extra' => 'x']],
            StrictFalseModel::metadata(),
        );
        $this->assertSame('x', $flexPayload['$set']['extra']);
    }

    public function test_validation_runs_before_insert_and_update(): void
    {
        $insert = $this->capture(fn () => User::create(['name' => 'A']));
        $this->assertArrayHasKey('name', $insert->errors());
        $this->assertArrayHasKey('email', $insert->errors());

        $negativeAge = $this->capture(fn () => User::query()->where('email', 'x@example.com')->update([
            '$set' => ['age' => -5],
        ]));
        $this->assertArrayHasKey('age', $negativeAge->errors());

        $unsetRequired = $this->capture(fn () => User::query()->update([
            '$unset' => ['name' => ''],
        ]));
        $this->assertArrayHasKey('name', $unsetRequired->errors());

        $nonNumericInc = $this->capture(fn () => User::query()->update([
            '$inc' => ['name' => 1],
        ]));
        $this->assertArrayHasKey('name', $nonNumericInc->errors());

        $invalidPush = $this->capture(fn () => User::query()->update([
            '$push' => ['tags' => ['$each' => [['bad']]]],
        ]));
        $this->assertArrayHasKey('tags.0', $invalidPush->errors());

        $replacement = $this->capture(fn () => User::query()->update([
            'name' => 'Only Name',
        ]));
        $this->assertArrayHasKey('email', $replacement->errors());
    }

    public function test_update_payload_casting_and_operators(): void
    {
        $meta = User::metadata();
        $objectId = new ObjectId();

        $payload = Validator::validateUpdate([
            '$set' => [
                'age' => '31',
                '_id' => $objectId,
                'created_at' => '2024-01-02 03:04:05',
            ],
        ], $meta);

        $this->assertSame(31, $payload['$set']['age']);
        $this->assertInstanceOf(ObjectId::class, $payload['$set']['_id']);
        $this->assertInstanceOf(UTCDateTime::class, $payload['$set']['created_at']);

        $increment = Validator::validateUpdate(['$inc' => ['age' => '2']], $meta);
        $this->assertSame(2, $increment['$inc']['age']);

        $pipeline = Validator::validateUpdate([['$set' => ['age' => '40']]], $meta);
        $this->assertSame(40, $pipeline[0]['$set']['age']);

        $push = Validator::validateUpdate(['$push' => ['tags' => ['$each' => ['a', 'b']]]], $meta);
        $this->assertSame(['a', 'b'], $push['$push']['tags']['$each']);

        $this->expectException(ValidationException::class);
        Validator::validateUpdate(['$push' => ['tags' => ['$each' => [new stdClass()]]]], $meta);
    }

    public function test_query_filter_values_are_cast_through_schema(): void
    {
        $objectId = new ObjectId();

        $filter = User::query()
            ->where('age', '30')
            ->where('_id', (string) $objectId)
            ->where('role', '=', 'admin')
            ->getFilter();

        $this->assertSame(30, $filter['age']);
        $this->assertInstanceOf(ObjectId::class, $filter['_id']);
        $this->assertSame((string) $objectId, (string) $filter['_id']);
        $this->assertSame('admin', $filter['role']);

        $inFilter = User::query()->whereIn('age', ['20', '30'])->getFilter();
        $this->assertSame([20, 30], $inFilter['age']['$in']);
    }
}
