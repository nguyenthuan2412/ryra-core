<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\SoftDeletes;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Scopes\Scope;
use Ryra\Core\Event\EventDispatcher;

/**
 * Model behaviour found missing or unsafe in review; runs on every driver.
 */
class ModelCorrectnessTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('docs', [
            'id' => 'id',
            'tenant_id' => 'int',
            'parent_id' => 'int',
            'title' => 'string',
            'views' => 'int',
            'note' => 'string',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ]);
        $this->createTable('labels', ['id' => 'id', 'name' => 'string']);
        $this->createTable('doc_label', ['doc_id' => 'int', 'label_id' => 'int', 'weight' => 'int']);

        DB::table('docs')->insert([
            ['id' => 1, 'tenant_id' => 1, 'parent_id' => null, 'title' => 'root-a', 'views' => 0, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
            ['id' => 2, 'tenant_id' => 1, 'parent_id' => 1, 'title' => 'child-a', 'views' => 3, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
            ['id' => 3, 'tenant_id' => 2, 'parent_id' => null, 'title' => 'root-b', 'views' => 9, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
            ['id' => 4, 'tenant_id' => 1, 'parent_id' => null, 'title' => 'trashed', 'views' => 1, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00', 'deleted_at' => '2024-02-01 00:00:00'],
        ]);
        DB::table('labels')->insert([['id' => 1, 'name' => 'red'], ['id' => 2, 'name' => 'blue'], ['id' => 3, 'name' => 'green']]);
        DB::table('doc_label')->insert([
            ['doc_id' => 1, 'label_id' => 1, 'weight' => 1],
            ['doc_id' => 1, 'label_id' => 2, 'weight' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        Doc::flushGlobalScopes();
        TenantDoc::flushGlobalScopes();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Safety
    // ---------------------------------------------------------------------

    public function test_reading_a_missing_attribute_never_calls_model_methods(): void
    {
        $doc = Doc::find(1);

        $this->assertNull($doc->delete);
        $this->assertNull($doc->forceDelete);
        $this->assertNull($doc->save);
        $this->assertNull($doc->refresh);

        $this->assertNotNull(DB::table('docs')->where('id', 1)->whereNull('deleted_at')->first());
    }

    public function test_relations_still_resolve_as_properties(): void
    {
        $child = Doc::find(2);

        $this->assertSame('root-a', $child->parent->title);
        $this->assertSame(['child-a'], Doc::find(1)->children->pluck('title')->all());
    }

    public function test_global_scope_is_not_bypassed_by_or_where(): void
    {
        TenantDoc::addGlobalScope(new TenantScope(1));

        $titles = TenantDoc::query()->where('title', 'root-b')->orWhere('views', '>', 2)->orderBy('id')->pluck('title')->all();

        // root-b belongs to tenant 2 and must never be visible.
        $this->assertSame(['child-a'], $titles);
    }

    public function test_soft_deletes_are_not_bypassed_by_or_where(): void
    {
        $titles = Doc::query()->where('title', 'trashed')->orWhere('views', '>', 5)->orderBy('id')->pluck('title')->all();

        $this->assertSame(['root-b'], $titles);
        $this->assertSame(0, Doc::query()->where('title', 'trashed')->orWhere('id', 4)->count());
    }

    public function test_find_applies_global_scopes(): void
    {
        TenantDoc::addGlobalScope(new TenantScope(1));

        $this->assertNull(TenantDoc::find(3));
        $this->assertSame('root-a', TenantDoc::find(1)?->title);
    }

    // ---------------------------------------------------------------------
    // Dirty tracking / saving
    // ---------------------------------------------------------------------

    public function test_changes_between_null_and_falsy_values_are_saved(): void
    {
        $doc = Doc::find(1);
        $this->assertNull($doc->note);

        $doc->note = '';
        $this->assertTrue($doc->isDirty('note'));
        $doc->save();
        $this->assertSame('', DB::table('docs')->where('id', 1)->value('note'));

        $doc->parent_id = 0;
        $this->assertTrue($doc->isDirty('parent_id'));
        $doc->save();
        $this->assertSame(0, DB::table('docs')->where('id', 1)->value('parent_id'));

        $doc->note = null;
        $this->assertTrue($doc->isDirty());
        $doc->save();
        $this->assertNull(DB::table('docs')->where('id', 1)->value('note'));
    }

    public function test_equivalent_numeric_values_are_not_dirty(): void
    {
        $doc = Doc::find(2);

        $doc->views = '3';
        $this->assertFalse($doc->isDirty('views'));
        $this->assertSame([], $doc->getDirty());
    }

    public function test_saving_a_clean_model_runs_no_query_and_keeps_updated_at(): void
    {
        $doc = Doc::find(1);
        DB::connection()->enableQueryLog();

        $this->assertTrue($doc->save());

        $this->assertSame([], DB::connection()->getQueryLog());
        $this->assertSame('2024-01-01 00:00:00', DB::table('docs')->where('id', 1)->value('updated_at'));
    }

    public function test_updated_event_only_fires_when_something_changed(): void
    {
        $dispatcher = new EventDispatcher();
        $fired = [];
        $dispatcher->listen(Doc::eventName('updated'), function () use (&$fired): void {
            $fired[] = 'updated';
        });
        Model::setEventDispatcher($dispatcher);

        $doc = Doc::find(1);
        $doc->save();
        $this->assertSame([], $fired);

        $doc->title = 'changed';
        $doc->save();
        $this->assertSame(['updated'], $fired);
    }

    // ---------------------------------------------------------------------
    // destroy() / relations
    // ---------------------------------------------------------------------

    public function test_destroy_fires_delete_events_for_each_model(): void
    {
        $dispatcher = new EventDispatcher();
        $deleted = [];
        $dispatcher->listen(Doc::eventName('deleted'), function (Doc $doc) use (&$deleted): void {
            $deleted[] = $doc->id;
        });
        Model::setEventDispatcher($dispatcher);

        $this->assertSame(2, Doc::destroy([1, 2, 99]));

        sort($deleted);
        $this->assertSame([1, 2], $deleted);
        $this->assertNotNull(DB::table('docs')->where('id', 1)->value('deleted_at'));
    }

    public function test_where_has_on_a_self_referencing_relation(): void
    {
        $this->assertSame(['root-a'], Doc::query()->whereHas('children')->pluck('title')->all());
        $this->assertSame(['child-a'], Doc::query()->whereHas('parent')->pluck('title')->all());
        $this->assertSame(
            ['root-a'],
            Doc::query()->whereHas('children', fn (Builder $q) => $q->where('views', '>', 1))->pluck('title')->all(),
        );
        $this->assertSame(1, Doc::query()->withCount('children')->find(1)->children_count);
    }

    public function test_has_and_doesnt_have(): void
    {
        $this->assertSame(['root-a'], Doc::query()->has('labels')->pluck('title')->all());
        $this->assertSame(['root-a'], Doc::query()->has('labels', '>=', 2)->pluck('title')->all());
        $this->assertSame([], Doc::query()->has('labels', '>', 2)->pluck('title')->all());
        $this->assertSame(['child-a', 'root-b'], Doc::query()->doesntHave('labels')->orderBy('id')->pluck('title')->all());
    }

    public function test_sync_updates_pivot_attributes_of_existing_rows(): void
    {
        $doc = Doc::find(1);

        $changes = $doc->labels()->sync([1 => ['weight' => 5], 3 => ['weight' => 2]]);

        $this->assertSame(['3'], array_map('strval', $changes['attached']));
        $this->assertSame(['2'], array_map('strval', $changes['detached']));
        $this->assertSame(['1'], array_map('strval', $changes['updated']));
        $this->assertSame(
            [1 => 5, 3 => 2],
            DB::table('doc_label')->where('doc_id', 1)->orderBy('label_id')->pluck('weight', 'label_id')->all(),
        );
    }

    public function test_eager_loading_with_no_parent_keys_runs_no_query(): void
    {
        $docs = Doc::query()->whereNull('parent_id')->get();
        DB::connection()->enableQueryLog();

        Model::eagerLoadRelations($docs->all(), ['parent']);

        $this->assertSame([], DB::connection()->getQueryLog());
        $this->assertNull($docs->first()->parent);
    }
}

#[Table('docs')]
#[Timestamps]
#[SoftDeletes]
#[Fillable(['tenant_id', 'parent_id', 'title', 'views', 'note'])]
class Doc extends Model
{
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Doc::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Doc::class, 'parent_id');
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'doc_label', 'doc_id', 'label_id');
    }
}

#[Table('docs')]
#[Fillable(['tenant_id', 'title', 'views'])]
class TenantDoc extends Model
{
}

#[Table('labels')]
#[Fillable(['name'])]
class Label extends Model
{
}

final class TenantScope implements Scope
{
    public function __construct(private readonly int $tenant)
    {
    }

    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->getTable().'.tenant_id', '=', $this->tenant);
    }
}
