<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use InvalidArgumentException;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;
use RuntimeException;

/**
 * Query builder behaviour that must hold on every driver: safety of
 * identifiers/operators, aggregate algorithms, chunking, and UPDATE/DELETE
 * with joins, ORDER BY and LIMIT.
 */
class QueryCorrectnessTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('items', [
            'id' => 'id',
            'category' => 'string',
            'name' => 'string',
            'qty' => 'int|default:0',
        ]);
        $this->createTable('categories', ['id' => 'id', 'slug' => 'string', 'active' => 'int|default:1']);

        DB::table('categories')->insert([
            ['id' => 1, 'slug' => 'fruit', 'active' => 1],
            ['id' => 2, 'slug' => 'veg', 'active' => 0],
        ]);

        DB::table('items')->insert([
            ['id' => 1, 'category' => 'fruit', 'name' => 'apple', 'qty' => 5],
            ['id' => 2, 'category' => 'fruit', 'name' => 'banana', 'qty' => 0],
            ['id' => 3, 'category' => 'veg', 'name' => 'carrot', 'qty' => 7],
            ['id' => 4, 'category' => 'veg', 'name' => 'daikon', 'qty' => 1],
            ['id' => 5, 'category' => 'fruit', 'name' => 'elderberry', 'qty' => 2],
        ]);
    }

    // ---------------------------------------------------------------------
    // Injection safety
    // ---------------------------------------------------------------------

    public function test_unknown_where_operators_are_rejected(): void
    {
        foreach ([
            fn () => DB::table('items')->where('id', '= 1 or 1 = 1 --', 1),
            fn () => DB::table('items')->orWhere('id', 'union select', 1),
            fn () => DB::table('items')->having('qty', '> 0; drop table items', 1),
            fn () => DB::table('items')->whereColumn('id', '= id or 1 = 1 --', 'qty'),
            fn () => DB::table('items')->join('categories', 'categories.slug', 'or 1=1 --', 'items.category'),
            fn () => DB::table('items')->whereDate('name', '= 1 or 1', '2020-01-01'),
            fn () => DB::table('items')->whereJsonLength('name', '= 1 or 1', 2),
        ] as $build) {
            try {
                $build();
                $this->fail('An invalid operator was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_valid_operators_are_case_insensitive_and_still_work(): void
    {
        $this->assertSame(2, DB::table('items')->where('name', 'LIKE', '%r%')->count());
        $this->assertSame(1, DB::table('items')->where('name', 'not like', 'a%')->where('id', '<', 3)->count());
        $this->assertSame(4, DB::table('items')->where('id', '<>', 1)->count());
        $this->assertSame(4, DB::table('items')->where('id', '!=', 1)->count());
    }

    public function test_identifiers_are_always_quoted_never_executed(): void
    {
        $payload = 'id; delete from items; --';

        // The payload becomes one quoted identifier. MySQL and PostgreSQL
        // reject the unknown column; SQLite falls back to reading an unknown
        // double-quoted identifier as a string literal. Either way the
        // injected statement never runs.
        $grammar = DB::connection()->getQueryGrammar();
        $this->assertStringContainsString(
            $grammar->wrap($payload),
            DB::table('items')->orderBy($payload)->toSql(),
        );
        $this->assertStringContainsString(
            $grammar->wrap('(select 1)').' as '.$grammar->wrap('x'),
            DB::table('items')->select('(select 1) as x')->toSql(),
        );

        foreach ([
            fn () => DB::table('items')->orderBy($payload)->get(),
            fn () => DB::table('items')->select('(select 1) as x')->get(),
        ] as $run) {
            try {
                $run();
                $this->assertSame('sqlite', $this->driver(), 'A quoted unknown column should fail.');
            } catch (QueryException) {
                $this->assertNotSame('sqlite', $this->driver());
            }
        }

        $this->assertSame(5, DB::table('items')->count());
    }

    public function test_raw_expressions_are_the_way_to_select_functions(): void
    {
        $row = DB::table('items')->select(DB::raw('count(*) as total'))->first();
        $this->assertSame(5, (int) $row['total']);

        $rows = DB::table('items')->select('category', new Expression('sum(qty) as qty'))
            ->groupBy('category')->orderBy('category')->get()->all();
        $this->assertSame(7, (int) $rows[0]['qty']);
    }

    public function test_order_direction_is_validated(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DB::table('items')->orderBy('id', 'desc, (select 1)');
    }

    // ---------------------------------------------------------------------
    // Aggregates over grouped / distinct / union queries
    // ---------------------------------------------------------------------

    public function test_count_of_a_grouped_query_counts_groups(): void
    {
        $this->assertSame(2, DB::table('items')->groupBy('category')->count());
        $this->assertSame(
            1,
            DB::table('items')->select('category')->groupBy('category')->havingRaw('count(*) > ?', [2])->count(),
        );
    }

    public function test_count_of_a_distinct_query_counts_distinct_rows(): void
    {
        $this->assertSame(2, DB::table('items')->select('category')->distinct()->count());
    }

    public function test_aggregate_of_a_union_covers_every_part(): void
    {
        $query = DB::table('items')->select('qty')->where('category', 'fruit')
            ->unionAll(DB::table('items')->select('qty')->where('category', 'veg'));

        $this->assertSame(5, $query->count());
        $this->assertSame(15, (clone $query)->sum('qty'));
    }

    public function test_paginate_a_grouped_query(): void
    {
        $page = DB::table('items')->select('category')->selectRaw('count(*) as n')
            ->groupBy('category')->orderBy('category')->paginate(1, 2);

        $this->assertSame(2, $page->total);
        $this->assertSame('veg', $page->items->first()['category']);
    }

    // ---------------------------------------------------------------------
    // Chunking
    // ---------------------------------------------------------------------

    public function test_chunk_requires_an_order(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('orderBy');

        DB::table('items')->chunk(2, fn () => null);
    }

    public function test_chunk_visits_every_row_exactly_once(): void
    {
        $seen = [];

        DB::table('items')->orderBy('id')->chunk(2, function ($rows) use (&$seen): void {
            foreach ($rows as $row) {
                $seen[] = $row['id'];
            }
        });

        $this->assertSame([1, 2, 3, 4, 5], $seen);
    }

    public function test_chunk_by_id_ignores_other_orderings_and_keeps_or_groups(): void
    {
        $seen = [];

        DB::table('items')
            ->where('category', 'veg')
            ->orWhere('qty', '>', 1)
            ->orderBy('name', 'desc')
            ->chunkById(1, function ($rows) use (&$seen): void {
                foreach ($rows as $row) {
                    $seen[] = $row['id'];
                }
            });

        // veg (3, 4) or qty > 1 (1, 3, 5), each once, in id order.
        $this->assertSame([1, 3, 4, 5], $seen);
    }

    public function test_lazy_streams_in_chunks_without_loading_everything(): void
    {
        DB::connection()->enableQueryLog();

        $ids = DB::table('items')->orderBy('id')->lazy(2)->map(fn ($row) => $row['id'])->all();

        $this->assertSame([1, 2, 3, 4, 5], array_values($ids));
        // 3 pages of at most 2 rows.
        $this->assertCount(3, DB::connection()->getQueryLog());
    }

    public function test_lazy_by_id_with_or_where(): void
    {
        $ids = DB::table('items')->where('id', 1)->orWhere('id', 5)->lazyById(1)
            ->map(fn ($row) => $row['id'])->values()->all();

        $this->assertSame([1, 5], $ids);
    }

    // ---------------------------------------------------------------------
    // UPDATE / DELETE with ORDER BY, LIMIT and JOIN
    // ---------------------------------------------------------------------

    public function test_update_with_order_and_limit_only_touches_limited_rows(): void
    {
        $affected = DB::table('items')->orderBy('id', 'desc')->limit(2)->update(['qty' => 100]);

        $this->assertSame(2, $affected);
        $this->assertSame([4, 5], DB::table('items')->where('qty', 100)->orderBy('id')->pluck('id')->all());
    }

    public function test_delete_with_order_and_limit_only_removes_limited_rows(): void
    {
        $this->assertSame(1, DB::table('items')->where('category', 'fruit')->orderBy('qty')->limit(1)->delete());
        $this->assertNull(DB::table('items')->where('id', 2)->first());
        $this->assertSame(4, DB::table('items')->count());
    }

    public function test_update_with_join(): void
    {
        $affected = DB::table('items')
            ->join('categories', 'categories.slug', '=', 'items.category')
            ->where('categories.active', 0)
            ->update(['items.qty' => 0]);

        $this->assertSame(2, $affected);
        $this->assertSame([0, 0], DB::table('items')->where('category', 'veg')->pluck('qty')->all());
        $this->assertSame(7, DB::table('items')->where('category', 'fruit')->sum('qty'));
    }

    public function test_delete_with_join(): void
    {
        $deleted = DB::table('items')
            ->join('categories', 'categories.slug', '=', 'items.category')
            ->where('categories.active', 0)
            ->delete();

        $this->assertSame(2, $deleted);
        $this->assertSame(['fruit'], DB::table('items')->distinct()->pluck('category')->all());
    }

    public function test_increment_respects_where_groups(): void
    {
        DB::table('items')->where(fn (Builder $q) => $q->where('id', 1)->orWhere('id', 2))->increment('qty', 10);

        $this->assertSame([15, 10, 7], DB::table('items')->whereIn('id', [1, 2, 3])->orderBy('id')->pluck('qty')->all());
    }

    // ---------------------------------------------------------------------
    // Misc
    // ---------------------------------------------------------------------

    public function test_find_on_query_builder_and_value_with_qualified_column(): void
    {
        $this->assertSame('carrot', DB::table('items')->find(3)['name']);
        $this->assertSame(
            'fruit',
            DB::table('items')->join('categories', 'categories.slug', '=', 'items.category')
                ->where('items.id', 1)->value('categories.slug'),
        );
    }

    public function test_where_in_with_many_integer_values(): void
    {
        // More values than SQLite (32766) / PostgreSQL & MySQL (65535) allow
        // as bound parameters.
        $ids = range(1, 70000);

        $this->assertSame(5, DB::table('items')->whereIntegerInRaw('id', $ids)->count());
    }

    public function test_has_table(): void
    {
        $this->assertTrue(DB::connection()->hasTable('items'));
        $this->assertFalse(DB::connection()->hasTable('nope'));
    }
}
