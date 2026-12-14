<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use DateTimeImmutable;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Collection\Collection as BaseCollection;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Tests\Fixtures\User;

class CollectionTest extends TestCase
{
    public function test_extends_core_collection(): void
    {
        $collection = new Collection([1, 2, 3]);

        $this->assertInstanceOf(BaseCollection::class, $collection);
        $this->assertSame([1, 2, 3], $collection->all());
    }

    public function test_make_find_and_first_where(): void
    {
        $collection = Collection::make([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $this->assertSame(['id' => 2, 'name' => 'Bob'], $collection->find(2));
        $this->assertNull($collection->find(99));
        $this->assertSame(['id' => 2, 'name' => 'Bob'], $collection->firstWhere('name', 'Bob'));
    }

    public function test_contains_is_strict_for_single_values(): void
    {
        $collection = new Collection([1, 2, 3]);

        $this->assertTrue($collection->contains(2));
        $this->assertFalse($collection->contains('2'));
        $this->assertTrue($collection->contains(fn (int $value): bool => $value > 2));
    }

    public function test_contains_objects_uses_identity(): void
    {
        $a = new \stdClass();
        $a->id = 1;
        $b = new \stdClass();
        $b->id = 1;

        $collection = new Collection([$a]);

        $this->assertTrue($collection->contains($a));
        $this->assertFalse($collection->contains($b));
    }

    public function test_contains_key_value_lookup(): void
    {
        $collection = new Collection([
            ['name' => 'Alice'],
            ['name' => 'Bob'],
        ]);

        $this->assertTrue($collection->contains('name', 'Bob'));
        $this->assertFalse($collection->contains('name', 'Eve'));
    }

    public function test_collect_keeps_database_collection_type(): void
    {
        $collection = new Collection([1, 2]);

        $this->assertInstanceOf(Collection::class, $collection->collect());
        $this->assertSame([1, 2], $collection->collect()->all());
    }

    public function test_inherited_builder_methods_return_database_collection(): void
    {
        $collection = (new Collection([1, 2, 3]))->map(fn (int $value): int => $value * 2);

        $this->assertInstanceOf(Collection::class, $collection);
        $this->assertSame([2, 4, 6], $collection->all());
        $this->assertSame([1, 2], (new Collection([1, 2, 3]))->take(2)->all());
    }

    public function test_to_array_converts_models_json_and_dates(): void
    {
        $user = new User(['name' => 'Alice', 'password' => 'secret']);
        $json = new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['json' => true];
            }
        };
        $date = new DateTimeImmutable('2024-05-15 10:30:00');

        $collection = new Collection([$user, $json, $date]);

        $array = $collection->toArray();

        $this->assertSame('Alice', $array[0]['name']);
        $this->assertArrayNotHasKey('password', $array[0]);
        $this->assertSame('User:Alice', $array[0]['display_name']);
        $this->assertSame(['json' => true], $array[1]);
        $this->assertSame('2024-05-15 10:30:00', $array[2]);
    }

    public function test_json_serialize_uses_to_array(): void
    {
        $collection = new Collection([
            new DateTimeImmutable('2024-01-02 03:04:05'),
        ]);

        $this->assertSame(['2024-01-02 03:04:05'], $collection->jsonSerialize());
    }

    public function test_to_array_recursively_converts_nested_collections(): void
    {
        $nested = new Collection([new Collection([1, 2])]);
        $user = new User(['name' => 'Bob']);

        $this->assertSame([[1, 2]], $nested->toArray());
        $this->assertSame(['name' => 'Bob', 'display_name' => 'User:Bob'], $user->toArray());
    }
}
