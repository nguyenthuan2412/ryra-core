<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\Database\Casts\AsBoolean;
use Ryra\Core\Database\Casts\AsInteger;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Attributes\Accessor;
use Ryra\Core\Database\Attributes\Appends;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Event;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Guarded;
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Mutator;
use Ryra\Core\Database\Attributes\PrimaryKey;
use Ryra\Core\Database\Attributes\SoftDeletes;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Metadata\MetadataCache;
use Ryra\Core\Database\Model;

class MetadataCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MetadataCache::flush();
        Model::flushMetadata();
        Model::unsetEventDispatcher();
    }

    protected function tearDown(): void
    {
        MetadataCache::flush();
        Model::flushMetadata();
        Model::unsetEventDispatcher();

        parent::tearDown();
    }

    public function test_metadata_attributes_are_parsed(): void
    {
        $meta = MetadataCache::get(MetadataFixtureModel::class);

        $this->assertSame(MetadataFixtureModel::class, $meta->class);
        $this->assertSame('metadata_models', $meta->table);
        $this->assertSame('analytics', $meta->connection);
        $this->assertSame('uuid', $meta->primaryKey);
        $this->assertFalse($meta->incrementing);
        $this->assertTrue($meta->timestamps);
        $this->assertSame('created_on', $meta->createdAt);
        $this->assertSame('updated_on', $meta->updatedAt);
        $this->assertTrue($meta->softDeletes);
        $this->assertSame('removed_at', $meta->deletedAt);
        $this->assertSame(['a' => AsInteger::class, 'b' => AsBoolean::class], $meta->casts);
        $this->assertSame(['name', 'email'], $meta->fillable);
        $this->assertSame(['secret'], $meta->guarded);
        $this->assertTrue(isset($meta->fillableSet['name']));
        $this->assertTrue(isset($meta->guardedSet['secret']));
        $this->assertSame(['password', 'token'], $meta->hidden);
        $this->assertTrue(isset($meta->hiddenSet['password']));
        $this->assertSame(['full', 'other'], $meta->appends);
        $this->assertSame('fullAccessor', $meta->accessors['full']);
        $this->assertSame('secretMutator', $meta->mutators['secret']);
    }

    public function test_event_attributes_and_legacy_hooks_are_parsed(): void
    {
        $meta = MetadataCache::get(MetadataFixtureModel::class);

        $this->assertSame(['saving' => ['handleSaving']], ['saving' => $meta->events['saving']]);
        $this->assertArrayNotHasKey('creating', $meta->events);
        $this->assertSame(['onDeleted'], $meta->events['deleted']);
    }

    public function test_event_attribute_priority_over_legacy_hook(): void
    {
        $meta = MetadataCache::get(EventPrecedenceMetaModel::class);

        $this->assertSame(['handleSaving'], $meta->events['saving']);
    }

    public function test_plain_model_uses_tableize_and_defaults(): void
    {
        $meta = MetadataCache::get(PlainMetadataFixtureModel::class);

        $this->assertSame('plain_metadata_fixture_models', $meta->table);
        $this->assertNull($meta->connection);
        $this->assertSame('id', $meta->primaryKey);
        $this->assertTrue($meta->incrementing);
        $this->assertFalse($meta->timestamps);
        $this->assertFalse($meta->softDeletes);
        $this->assertSame([], $meta->casts);
        $this->assertSame([], $meta->events);
    }

    public function test_metadata_is_cached_per_class(): void
    {
        $first = MetadataCache::get(MetadataFixtureModel::class);
        $second = MetadataCache::get(MetadataFixtureModel::class);

        $this->assertSame($first, $second);
    }

    public function test_flush_clears_metadata_cache(): void
    {
        $first = MetadataCache::get(MetadataFixtureModel::class);

        MetadataCache::flush();

        $second = MetadataCache::get(MetadataFixtureModel::class);

        $this->assertNotSame($first, $second);
    }

    public function test_model_metadata_cache_and_flush_metadata(): void
    {
        $first = MetadataFixtureModel::metadata();
        $this->assertSame($first, MetadataFixtureModel::metadata());

        Model::flushMetadata();

        $second = MetadataFixtureModel::metadata();

        $this->assertNotSame($first, $second);
        $this->assertSame($first->table, $second->table);
    }

    public function test_event_attribute_stringable(): void
    {
        $attribute = new Event('saving');

        $this->assertSame('saving', (string) $attribute);
        $this->assertSame('saving', $attribute->event);
    }

    public function test_event_precedence_fixture_is_parsed(): void
    {
        $meta = MetadataCache::get(EventPrecedenceMetaModel::class);

        $this->assertSame(['handleSaving'], $meta->events['saving']);
    }
}

#[Table('metadata_models', connection: 'analytics')]
#[PrimaryKey('uuid', incrementing: false)]
#[Timestamps(createdAt: 'created_on', updatedAt: 'updated_on')]
#[SoftDeletes('removed_at')]
#[Casts(['a' => AsInteger::class])]
#[Casts(['b' => AsBoolean::class])]
#[Fillable(['name'])]
#[Fillable(['email'])]
#[Guarded(['secret'])]
#[Hidden(['password'])]
#[Hidden(['token'])]
#[Appends(['full'])]
#[Appends(['other'])]
class MetadataFixtureModel extends Model
{
    #[Accessor('full')]
    public function fullAccessor(mixed $value): string
    {
        return 'full:'.(string) $value;
    }

    #[Mutator('secret')]
    public function secretMutator(mixed $value): string
    {
        return 'secret:'.$value;
    }

    #[Event('saving')]
    public function handleSaving(): void
    {
    }

    #[Event('creating')]
    protected function protectedCreating(): void
    {
    }

    public function onDeleted(): void
    {
    }
}

#[Table('metadata_models')]
class EventPrecedenceMetaModel extends Model
{
    #[Event('saving')]
    public function handleSaving(): void
    {
    }

    public function onSaving(): void
    {
    }
}

class PlainMetadataFixtureModel extends Model
{
}
