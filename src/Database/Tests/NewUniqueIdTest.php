<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\PrimaryKey;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;

class NewUniqueIdTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        DB::statement('CREATE TABLE unique_id_items (id TEXT PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE plain_string_items (id TEXT, name TEXT)');
        DB::statement('CREATE TABLE incrementing_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');

        UniqueIdItem::$generated = 0;
        IncrementingItemWithUniqueId::$generated = 0;
    }

    public function test_base_model_new_unique_id_returns_null(): void
    {
        $this->assertNull((new PlainStringItem())->newUniqueId());
    }

    public function test_non_incrementing_model_gets_generated_id_on_insert(): void
    {
        $item = UniqueIdItem::create(['name' => 'first']);

        $this->assertSame('uid-1', $item->getKey());
        $this->assertSame(1, UniqueIdItem::$generated);
        $this->assertTrue($item->exists());

        $found = UniqueIdItem::find('uid-1');
        $this->assertNotNull($found);
        $this->assertSame('first', $found->name);
    }

    public function test_each_insert_gets_a_new_id(): void
    {
        $a = UniqueIdItem::create(['name' => 'a']);
        $b = UniqueIdItem::create(['name' => 'b']);

        $this->assertSame('uid-1', $a->getKey());
        $this->assertSame('uid-2', $b->getKey());
        $this->assertSame(2, (int) DB::table('unique_id_items')->count());
    }

    public function test_explicit_id_is_not_overwritten(): void
    {
        $item = new UniqueIdItem();
        $item->setAttribute('id', 'manual');
        $item->setAttribute('name', 'manual');
        $item->save();

        $this->assertSame('manual', $item->getKey());
        $this->assertSame(0, UniqueIdItem::$generated);
        $this->assertNotNull(UniqueIdItem::find('manual'));
    }

    public function test_update_does_not_regenerate_id(): void
    {
        $item = UniqueIdItem::create(['name' => 'before']);
        $item->setAttribute('name', 'after');
        $item->save();

        $this->assertSame('uid-1', $item->getKey());
        $this->assertSame(1, UniqueIdItem::$generated);
        $this->assertSame('after', UniqueIdItem::find('uid-1')->name);
    }

    public function test_non_incrementing_model_without_override_leaves_id_unset(): void
    {
        $item = PlainStringItem::create(['name' => 'no-id']);

        $this->assertNull($item->getKey());
        $this->assertNull(DB::table('plain_string_items')->where('name', '=', 'no-id')->first()['id'] ?? null);
    }

    public function test_incrementing_model_does_not_call_new_unique_id(): void
    {
        $item = IncrementingItemWithUniqueId::create(['name' => 'auto']);

        $this->assertSame(0, IncrementingItemWithUniqueId::$generated);
        $this->assertEquals(1, $item->getKey());
    }
}

#[Table('unique_id_items')]
#[PrimaryKey('id', incrementing: false, type: 'string')]
#[Fillable(['name'])]
class UniqueIdItem extends Model
{
    public static int $generated = 0;

    public function newUniqueId(): mixed
    {
        return 'uid-'.(++static::$generated);
    }
}

#[Table('plain_string_items')]
#[PrimaryKey('id', incrementing: false, type: 'string')]
#[Fillable(['name'])]
class PlainStringItem extends Model
{
}

#[Table('incrementing_items')]
#[Fillable(['name'])]
class IncrementingItemWithUniqueId extends Model
{
    public static int $generated = 0;

    public function newUniqueId(): mixed
    {
        return 'should-not-be-used-'.(++static::$generated);
    }
}
