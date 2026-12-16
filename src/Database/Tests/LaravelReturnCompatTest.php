<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\Collection\Collection as BaseCollection;
use Ryra\Core\Collection\LazyCollection;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;

/**
 * Return values / scoping that must match Laravel.
 */
class LaravelReturnCompatTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        DB::statement('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, qty INTEGER DEFAULT 0, note TEXT)');
        DB::statement(
            'CREATE TABLE stamped_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, qty INTEGER DEFAULT 0, '
            .'created_at TEXT, updated_at TEXT)'
        );

        foreach (['a', 'b', 'c'] as $name) {
            CompatItem::create(['name' => $name, 'qty' => 1]);
        }
    }

    /** @return array<string, array{name: string, qty: int}> */
    private function rows(): array
    {
        $rows = [];

        foreach (DB::table('items')->orderBy('id')->get() as $row) {
            $rows[$row['name']] = (int) $row['qty'];
        }

        return $rows;
    }

    /* ----- Model::update / increment / decrement -------------------------- */

    public function test_model_update_changes_only_that_record_and_returns_bool(): void
    {
        $item = CompatItem::query()->where('name', 'a')->first();

        $this->assertTrue($item->update(['name' => 'X']));
        $this->assertSame('X', $item->name);
        $this->assertFalse($item->isDirty());
        $this->assertSame(['X' => 1, 'b' => 1, 'c' => 1], $this->rows());
    }

    public function test_model_update_on_unsaved_model_returns_false_and_writes_nothing(): void
    {
        $this->assertFalse((new CompatItem())->update(['name' => 'X']));
        $this->assertSame(['a' => 1, 'b' => 1, 'c' => 1], $this->rows());
    }

    public function test_model_increment_and_decrement_change_only_that_record(): void
    {
        $item = CompatItem::query()->where('name', 'b')->first();

        $this->assertSame(1, $item->increment('qty'));
        $this->assertSame(1, $item->increment('qty', 5, ['note' => 'bumped']));
        $this->assertSame(1, $item->decrement('qty', 2));

        $this->assertSame(5, (int) $item->qty);
        $this->assertSame('bumped', $item->note);
        $this->assertFalse($item->isDirty());
        $this->assertSame(['a' => 1, 'b' => 5, 'c' => 1], $this->rows());
        $this->assertSame('bumped', DB::table('items')->where('name', 'b')->value('note'));
    }

    public function test_model_increment_touches_updated_at_when_timestamps_enabled(): void
    {
        $item = StampedCompatItem::create(['name' => 'x', 'qty' => 1]);
        DB::table('stamped_items')->update(['updated_at' => '2000-01-01 00:00:00']);
        $item->refresh();

        $this->assertSame(1, $item->increment('qty'));

        $row = DB::table('stamped_items')->first();
        $this->assertSame(2, (int) $row['qty']);
        $this->assertNotSame('2000-01-01 00:00:00', $row['updated_at']);
        $this->assertSame($row['updated_at'], $item->getAttributes()['updated_at']);
    }

    public function test_static_increment_runs_against_the_query_like_laravel(): void
    {
        $this->assertSame(3, CompatItem::increment('qty'));
        $this->assertSame(1, CompatItem::where('name', 'a')->decrement('qty'));
        $this->assertSame(['a' => 1, 'b' => 2, 'c' => 2], $this->rows());
    }

    public function test_model_increment_fires_updating_and_updated(): void
    {
        Model::setEventDispatcher(new \Ryra\Core\Event\EventDispatcher());

        $item = CompatItem::query()->where('name', 'a')->first();
        $item->increment('qty');

        $this->assertSame(['updating', 'updated'], $item->events);
    }

    /* ----- Builder::delete($id) ------------------------------------------- */

    public function test_builder_delete_with_id_deletes_only_that_row(): void
    {
        $id = DB::table('items')->where('name', 'b')->value('id');

        $this->assertSame(1, DB::table('items')->delete($id));
        $this->assertSame(['a' => 1, 'c' => 1], $this->rows());
    }

    public function test_builder_delete_with_id_respects_table_alias_and_model_key(): void
    {
        $id = DB::table('items')->where('name', 'a')->value('id');

        $this->assertSame(1, DB::table('items as i')->delete($id));
        $this->assertSame(1, CompatItem::query()->delete(DB::table('items')->where('name', 'c')->value('id')));
        $this->assertSame(['b' => 1], $this->rows());
    }

    public function test_builder_delete_without_id_still_deletes_matching_rows(): void
    {
        $this->assertSame(2, DB::table('items')->where('name', '!=', 'a')->delete());
        $this->assertSame(['a' => 1], $this->rows());
    }

    /* ----- Aggregates ------------------------------------------------------ */

    public function test_sum_of_empty_set_is_zero_not_null(): void
    {
        $this->assertSame(0, DB::table('items')->where('id', 999)->sum('qty'));
        $this->assertSame(0, CompatItem::query()->where('id', 999)->sum('qty'));
    }

    public function test_sum_of_integers_is_int(): void
    {
        $this->assertSame(3, DB::table('items')->sum('qty'));
    }

    public function test_avg_min_max_of_empty_set_stay_null(): void
    {
        $this->assertNull(DB::table('items')->where('id', 999)->avg('qty'));
        $this->assertNull(DB::table('items')->where('id', 999)->min('qty'));
        $this->assertNull(DB::table('items')->where('id', 999)->max('qty'));
    }

    /* ----- pluck / cursor / lazy ------------------------------------------ */

    public function test_pluck_returns_collection(): void
    {
        $this->assertInstanceOf(BaseCollection::class, DB::table('items')->pluck('name'));
        $this->assertInstanceOf(BaseCollection::class, CompatItem::query()->pluck('name', 'id'));
    }

    public function test_cursor_and_lazy_return_lazy_collections(): void
    {
        foreach ([
            DB::table('items')->orderBy('id')->cursor(),
            DB::table('items')->orderBy('id')->lazy(),
            DB::table('items')->lazyById(2),
            CompatItem::query()->lazyById(2),
        ] as $lazy) {
            $this->assertInstanceOf(LazyCollection::class, $lazy);
            $this->assertSame(['a', 'b', 'c'], $lazy->map(fn ($row) => $row['name'])->values()->all());
        }

        $this->assertSame(
            ['c', 'b', 'a'],
            DB::table('items')->lazyByIdDesc(2)->map(fn ($row) => $row['name'])->values()->all(),
        );
    }

    public function test_cursor_hydrates_models_and_can_be_iterated_twice(): void
    {
        $cursor = CompatItem::query()->orderBy('id')->cursor();

        $this->assertContainsOnlyInstancesOf(CompatItem::class, iterator_to_array($cursor));
        $this->assertCount(3, iterator_to_array($cursor));
        $this->assertSame(2, $cursor->filter(fn (CompatItem $i) => $i->name !== 'b')->count());
    }
}

#[Table('items')]
#[Fillable(['name', 'qty', 'note'])]
class CompatItem extends Model
{
    /** @var list<string> */
    public array $events = [];

    #[\Ryra\Core\Database\Attributes\Event('updating')]
    public function onUpdatingEvent(): void
    {
        $this->events[] = 'updating';
    }

    #[\Ryra\Core\Database\Attributes\Event('updated')]
    public function onUpdatedEvent(): void
    {
        $this->events[] = 'updated';
    }
}

#[Table('stamped_items')]
#[Timestamps]
#[Fillable(['name', 'qty'])]
class StampedCompatItem extends Model
{
}
