<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use Closure;
use Ryra\Core\MongoDB\Metadata\MetadataCache;
use Ryra\Core\MongoDB\Model\Model;
use Ryra\Core\MongoDB\Tests\Fixtures\FillableModel;
use Ryra\Core\MongoDB\Tests\Fixtures\PlainModel;
use Ryra\Core\MongoDB\Tests\Fixtures\StrictFalseModel;
use Ryra\Core\MongoDB\Tests\Fixtures\TableFallbackModel;
use Ryra\Core\MongoDB\Tests\Fixtures\TimestampsModel;
use Ryra\Core\MongoDB\Tests\Fixtures\User;
use Ryra\Core\MongoDB\Tests\Fixtures\ValidatedModel;

class MetadataCacheTest extends MongoTestCase
{
    public function test_collection_names_from_attributes_table_and_default(): void
    {
        $this->assertSame('users', User::metadata()->collection);
        $this->assertNull(User::metadata()->connection);
        $this->assertSame('legacy_users', TableFallbackModel::metadata()->collection);
        $this->assertSame('plain_models', PlainModel::metadata()->collection);
        $this->assertSame('_id', User::metadata()->primaryKey);
    }

    public function test_schema_rules_are_normalized_and_cached(): void
    {
        $meta = User::metadata();

        $this->assertSame('int', $meta->schema['age']['type']);
        $this->assertSame(0, $meta->schema['age']['min']);
        $this->assertSame(150, $meta->schema['age']['max']);
        $this->assertSame(true, $meta->schema['active']['default']);
        $this->assertSame('array', $meta->schema['tags']['type']);
        $this->assertSame('string', $meta->schema['tags']['items']['type']);
        $this->assertSame('object', $meta->schema['address']['type']);
        $this->assertSame('string', $meta->schema['address']['schema']['city']['type']);
        $this->assertTrue($meta->schema['address']['schema']['city']['required']);
        $this->assertSame('string', TableFallbackModel::metadata()->schema['title']['type']);

        $this->assertSame('objectId', TimestampsModel::metadata()->schema['_id']['type']);
        $this->assertTrue(StrictFalseModel::metadata()->strict === false);
        $this->assertTrue($meta->strict);

        $this->assertTrue($meta->timestamps);
        $this->assertSame('date', $meta->schema['created_at']['type']);
        $this->assertSame('date', $meta->schema['updated_at']['type']);

        $this->assertCount(2, $meta->indexes);
        $this->assertSame(['email' => 1], $meta->indexes[0]['key']);
        $this->assertTrue($meta->indexes[0]['unique']);
        $this->assertSame(['age' => 1], $meta->indexes[1]['key']);
    }

    public function test_fillable_hidden_accessors_mutators_and_appends(): void
    {
        $meta = FillableModel::metadata();

        $this->assertSame(['name'], $meta->fillable);
        $this->assertArrayHasKey('name', $meta->fillableSet);
        $this->assertArrayNotHasKey('age', $meta->fillableSet);
        $this->assertSame(['password'], $meta->hidden);
        $this->assertArrayHasKey('password', $meta->hiddenSet);
        $this->assertSame(['display_name'], $meta->appends);
        $this->assertSame('displayName', $meta->accessors['display_name']);
        $this->assertSame('hashPassword', $meta->mutators['password']);
    }

    public function test_static_schema_method_supports_closures_and_tuples(): void
    {
        $meta = ValidatedModel::metadata();

        $this->assertSame('string', $meta->schema['name']['type']);
        $this->assertInstanceOf(Closure::class, $meta->schema['name']['default']);
        $this->assertIsArray($meta->schema['code']['validate']);
        $this->assertInstanceOf(Closure::class, $meta->schema['code']['validate']['validator']);
        $this->assertSame('Code must start with OK-.', $meta->schema['code']['validate']['message']);
        $this->assertSame(['string', 'null'], $meta->schema['nullable']['type']);
        $this->assertSame('object', $meta->schema['items']['items']['type']);
        $this->assertSame('string', $meta->schema['items']['items']['schema']['title']['type']);
        $this->assertSame('objectId', $meta->schema['_id']['type']);
    }

    public function test_static_property_schema_is_supported(): void
    {
        $meta = StaticSchemaFixtureModel::metadata();

        $this->assertSame('string', $meta->schema['title']['type']);
        $this->assertTrue($meta->schema['title']['required']);
    }

    public function test_metadata_is_cached_until_flush(): void
    {
        $first = User::metadata();
        $this->assertSame($first, User::metadata());

        User::flushMetadata();
        $second = User::metadata();

        $this->assertNotSame($first, $second);
        $this->assertSame('users', $second->collection);
        $this->assertNotSame($first, MetadataCache::get(User::class));
    }
}

class StaticSchemaFixtureModel extends Model
{
    /** @var array<string, mixed> */
    protected static array $schema = [
        'title' => ['type' => 'string', 'required' => true],
    ];
}
