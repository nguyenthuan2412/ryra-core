<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use AsyncMongo\BSON\ObjectId;
use Ryra\Core\MongoDB\Collection;
use Ryra\Core\MongoDB\Tests\Fixtures\User;

class CollectionTest extends MongoTestCase
{
    public function test_find_defaults_to_id_key_and_serializes_models(): void
    {
        $idA = new ObjectId();
        $idB = new ObjectId();

        $a = User::newFromBuilder(['_id' => $idA, 'name' => 'Alice', 'age' => 30, 'secret' => 'hidden']);
        $b = User::newFromBuilder(['_id' => $idB, 'name' => 'Bob', 'age' => 20, 'secret' => 'hidden']);

        $collection = new Collection([$a, $b, ['_id' => 'raw-1', 'name' => 'Raw']]);

        $this->assertSame($a, $collection->find($idA));
        $this->assertSame($a, $collection->find((string) $idA));
        $this->assertSame($b, $collection->find($idB, '_id'));
        $this->assertSame('Raw', $collection->find('raw-1')['name']);
        $this->assertNull($collection->find('missing'));

        $array = $collection->toArray();
        $this->assertCount(3, $array);
        $this->assertSame('Alice', $array[0]['name']);
        $this->assertArrayNotHasKey('secret', $array[0]);
        $this->assertSame('Raw', $array[2]['name']);
        $this->assertSame($array, $collection->jsonSerialize());

        $names = $collection->pluck('name')->all();
        $this->assertSame(['Alice', 'Bob', 'Raw'], $names);
    }

    public function test_collection_inherits_fluent_operations(): void
    {
        $collection = new Collection([1, 2, 3, 4]);

        $this->assertCount(4, $collection);
        $this->assertSame([2, 4], $collection->filter(static fn (int $value): bool => $value % 2 === 0)->values()->all());
        $this->assertSame([2, 4, 6, 8], $collection->map(static fn (int $value): int => $value * 2)->all());
        $this->assertSame(10, $collection->sum());
        $this->assertInstanceOf(Collection::class, $collection->collect());
    }
}
