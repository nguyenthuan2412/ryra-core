<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\Database\Attributes\Accessor;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\SoftDeletes;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Casts\AsDateTime;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DatabaseManager;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\MassAssignmentException;
use Ryra\Core\Database\Exceptions\ModelNotFoundException;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;
use Ryra\Core\Database\Query\Grammar;
use Ryra\Core\Database\Query\JoinClause;
use Ryra\Core\Database\Query\Operators;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Relations\HasManyThrough;
use Ryra\Core\Database\Relations\HasOne;
use Ryra\Core\Database\Relations\MorphMany;
use Ryra\Core\Database\Relations\MorphTo;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\Event\EventDispatcher;

/**
 * The branches the other suites left unexecuted (found by line coverage on
 * every driver): argument variants, guard clauses and error paths.
 */
class CoverageGapsTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('nodes', ['id' => 'id', 'parent_id' => 'int', 'name' => 'string', 'n' => 'int', 'deleted_at' => 'datetime']);
        $this->createTable('owners', ['id' => 'id', 'name' => 'string']);
        $this->createTable('pets', ['id' => 'id', 'owner_id' => 'int', 'name' => 'string']);
        $this->createTable('vets', ['id' => 'id', 'pet_id' => 'int', 'name' => 'string']);
        $this->createTable('owner_tag', ['owner_id' => 'string', 'tag_id' => 'int', 'note' => 'string']);
        $this->createTable('tags', ['id' => 'id', 'name' => 'string']);
        $this->createTable('stamps', ['id' => 'id', 'at' => 'datetime', 'updated_at' => 'datetime', 'created_at' => 'datetime']);
    }

    private function seed(): void
    {
        DB::table('nodes')->insert([
            ['id' => 1, 'parent_id' => null, 'name' => 'root', 'n' => 1, 'deleted_at' => null],
            ['id' => 2, 'parent_id' => 1, 'name' => 'a', 'n' => 2, 'deleted_at' => null],
            ['id' => 3, 'parent_id' => 1, 'name' => 'b', 'n' => 3, 'deleted_at' => null],
            ['id' => 4, 'parent_id' => 2, 'name' => 'a1', 'n' => 4, 'deleted_at' => null],
            ['id' => 5, 'parent_id' => 2, 'name' => 'gone', 'n' => 5, 'deleted_at' => '2024-01-01 00:00:00'],
        ]);
        DB::table('owners')->insert([['id' => 1, 'name' => 'O1'], ['id' => 2, 'name' => 'O2']]);
        DB::table('pets')->insert([['id' => 1, 'owner_id' => 1, 'name' => 'Rex'], ['id' => 2, 'owner_id' => 1, 'name' => 'Tom']]);
        DB::table('vets')->insert([['id' => 1, 'pet_id' => 1, 'name' => 'Dr A']]);
        DB::table('tags')->insert([['id' => 1, 'name' => 't1'], ['id' => 2, 'name' => 't2']]);
        static::syncSequences(DB::connection());
    }

    /** @return list<int> */
    private function ids(Builder $query): array
    {
        return $query->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /* ------------------------------------------------------------------
     * Builder: argument variants
     * ---------------------------------------------------------------- */

    public function test_from_and_order_by_expressions_and_string_subqueries(): void
    {
        $this->seed();

        $query = DB::query()->from(new Expression('(select id, name from '.$this->quoted('"nodes"').') '), 'x')->orderBy(new Expression('id desc'));
        $this->assertSame($this->quoted('select * from (select id, name from "nodes")  as "x" order by id desc'), $query->toSql());
        $this->assertSame(5, (int) $query->value('id'));
        $this->assertSame($this->quoted('select * from (select 1) as "t"'), DB::query()->from(new Expression('(select 1) as '.$this->quoted('"t"')))->toSql());

        $nodes = $this->quoted('"nodes"');
        $this->assertSame(2, DB::query()->fromSub('select * from '.$nodes.' where n > 2 and deleted_at is null', 's')->count());
        $this->assertSame(5, (int) DB::table('nodes')->selectSub('select max(n) from '.$nodes, 'm')->first()['m']);
        $this->assertSame(25, DB::table('nodes')->crossJoinSub('select id as x from '.$nodes, 'c')->count());
        $this->assertSame([5], $this->ids(DB::table('nodes')->whereSub('n', '=', 'select max(n) from '.$nodes)));
        $this->assertSame(2, DB::table('nodes')->joinSub('select id as pid from '.$nodes.' where id = 2', 'p', 'p.pid', '=', 'nodes.parent_id')->count());
        $this->assertSame([2, 3, 4, 5], $this->ids(DB::table('nodes')->whereIn('parent_id', fn (Builder $q) => $q->from('nodes')->select('id'))));
        $this->assertSame([2, 3], $this->ids(DB::table('nodes')->whereExists(DB::table('nodes as p')->whereColumn('p.id', 'nodes.parent_id')->where('p.id', 1))));
    }

    public function test_where_argument_shortcuts(): void
    {
        $this->seed();

        // where(col) alone means "col is null"; where(col, null) too.
        $this->assertSame([1], $this->ids(DB::table('nodes')->where('parent_id')));
        $this->assertSame([1], $this->ids(DB::table('nodes')->where('parent_id', null)));
        $this->assertSame([2, 3, 4, 5], $this->ids(DB::table('nodes')->where('parent_id', '<>', null)));
        $this->assertSame([1], $this->ids(DB::table('nodes')->where('parent_id', 'is', null)));

        // Operators that take an array.
        $this->assertSame([2, 3], $this->ids(DB::table('nodes')->where('id', 'in', [2, 3])));
        $this->assertSame([1, 4, 5], $this->ids(DB::table('nodes')->where('id', 'not in', [2, 3])));
        $this->assertSame([2, 3], $this->ids(DB::table('nodes')->where('id', 'between', [2, 3])));

        try {
            DB::table('nodes')->where('id', '>', null);
            $this->fail('">" null must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Illegal operator and value combination.', $e->getMessage());
        }

        // whereNot / orWhereNot in every argument form.
        $this->assertSame([2, 3, 4, 5], $this->ids(DB::table('nodes')->whereNot('name', 'root')));
        $this->assertSame([1, 2, 3, 5], $this->ids(DB::table('nodes')->whereNot('n', '=', 4)));
        $this->assertSame([2, 3, 4, 5], $this->ids(DB::table('nodes')->whereNot(['name' => 'root'])));
        $this->assertSame($this->quoted('select * from "nodes" where not ("name" = ?)'), DB::table('nodes')->whereNot('name', 'root')->toSql());
        $this->assertSame([1, 2, 3], $this->ids(DB::table('nodes')->where('id', 1)->orWhereNot('n', '>=', 4)));
        $this->assertSame([1, 3, 4, 5], $this->ids(DB::table('nodes')->where('id', 1)->orWhereNot('name', 'a')));
        $this->assertSame([2, 3, 4, 5], $this->ids(DB::table('nodes')->where('id', 0)->orWhereNot(['name' => 'root'])));
        $this->assertSame([1], $this->ids(DB::table('nodes')->where('id', 1)->orWhereNot(fn (Builder $q) => $q->where('id', '>', 0))));

        // whereNone with 2 and 3 arguments; orWhereNone.
        // (PostgreSQL never compares an integer column with a string: same types only.)
        $this->assertSame([4, 5], $this->ids(DB::table('nodes')->whereNone(['parent_id', 'n'], 1)->whereNone(['name'], '=', 'a')));
        // "id = 1 or not (...) and n < 4": AND binds tighter.
        $this->assertSame([1], $this->ids(DB::table('nodes')->where('id', 1)->orWhereNone(['name', 'name'], '!=', 'zzz')->where('n', '<', 4)));
        $this->assertSame([1, 3, 4, 5], $this->ids(DB::table('nodes')->where('id', 1)->orWhereNone(['name'], 'a')));

        // An empty nested group adds nothing; an empty nested query compiles to "1 = 1".
        $this->assertSame($this->quoted('select * from "nodes"'), DB::table('nodes')->whereNot([])->toSql());
        $empty = DB::table('nodes');
        $empty->wheres[] = ['type' => 'nested', 'query' => DB::table('nodes'), 'boolean' => 'and', 'not' => false];
        $this->assertSame($this->quoted('select * from "nodes" where (1 = 1)'), $empty->toSql());
        $this->assertSame(5, $empty->count());

        // Date wheres accept DateTimeInterface values.
        DB::table('stamps')->insert(['id' => 1, 'at' => '2024-02-29 13:14:15', 'updated_at' => null, 'created_at' => null]);
        $at = new \DateTimeImmutable('2024-02-29 13:14:15');
        foreach (['whereDate', 'whereTime', 'whereDay', 'whereMonth', 'whereYear'] as $method) {
            $this->assertSame(1, DB::table('stamps')->{$method}('at', $at)->count(), $method);
        }
        $this->assertSame(['13:14:15'], DB::table('stamps')->whereTime('at', $at)->getBindings());
        $this->assertSame([29], DB::table('stamps')->whereDay('at', $at)->getBindings());
        $this->assertSame([2], DB::table('stamps')->whereMonth('at', $at)->getBindings());

        // whereIntegerInRaw with no values: always false / always true.
        $this->assertSame(0, DB::table('nodes')->whereIntegerInRaw('id', [])->count());
        $this->assertSame(5, DB::table('nodes')->whereIntegerNotInRaw('id', [])->count());
        $this->assertSame($this->quoted('select * from "nodes" where 1 = 0'), DB::table('nodes')->whereIntegerInRaw('id', [])->toSql());
    }

    public function test_join_variants_and_validation(): void
    {
        $this->seed();

        // Closure join on an expression table.
        $query = DB::table('owners')->join(new Expression($this->quoted('"pets"')), fn (JoinClause $j) => $j->on('pets.owner_id', 'owners.id')->orOn('pets.owner_id', '=', 'owners.id'));
        $this->assertSame($this->quoted('select * from "owners" inner join "pets" on "pets"."owner_id" = "owners"."id" or "pets"."owner_id" = "owners"."id"'), $query->toSql());
        $this->assertSame(2, $query->count());

        // JoinClause where/orWhere with 2 and 3 arguments.
        $query = DB::table('owners')->join('pets', fn (JoinClause $j) => $j->on('pets.owner_id', '=', 'owners.id')->where('pets.name', 'Rex')->orWhere('pets.name', 'Tom')->orWhere('pets.name', '=', 'X'));
        $this->assertSame(['Rex', 'Tom', 'X'], $query->getJoinBindings());
        // "on a and b or c or d": the orWhere rows join every owner.
        $this->assertSame(3, $query->count());

        // joinSub with a closure ON, with a closure query, and the "where" form.
        $sub = fn (Builder $q) => $q->from('pets')->where('name', '!=', 'none');
        $query = DB::table('owners')->joinSub($sub, 'p', fn (JoinClause $j) => $j->on('p.owner_id', '=', 'owners.id')->where('p.name', 'Rex'));
        $this->assertSame(['none', 'Rex'], $query->getBindings());
        $this->assertSame(['O1'], $query->pluck('owners.name')->all());
        $this->assertSame(2, DB::table('owners')->joinSub($sub, 'p', 'p.owner_id', 'owners.id')->count());
        $query = DB::table('owners')->joinSub($sub, 'p', 'p.name', '=', 'Tom', 'inner', true);
        $this->assertSame($this->quoted('select * from "owners" inner join (select * from "pets" where "name" != ?) as "p" on "p"."name" = ?'), $query->toSql());
        $this->assertSame(['none', 'Tom'], $query->getBindings());
        $this->assertSame(2, $query->count());
        $this->assertSame(4, DB::table('owners')->crossJoinSub(fn (Builder $q) => $q->from('pets'), 'p')->count());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('join() needs the column to join on.');
        DB::table('owners')->join('pets', 'pets.owner_id');
    }

    public function test_union_with_closure_and_add_select_on_star(): void
    {
        $this->seed();

        $query = DB::table('nodes')->select('id')->where('id', 1)->union(fn (Builder $q) => $q->from('nodes')->select('id')->where('id', 2));
        $this->assertSame([1, 2], array_map('intval', array_column($query->get()->all(), 'id')));

        $query = DB::table('nodes')->addSelect('id', 'name');
        $this->assertSame($this->quoted('select "id", "name" from "nodes"'), $query->toSql());
    }

    public function test_find_find_or_fail_value_and_sole_value_variants(): void
    {
        $this->seed();

        $this->assertSame([2, 3], array_map(fn ($r) => (int) $r['id'], DB::table('nodes')->find([2, 3])->all()));
        $this->assertCount(2, DB::table('nodes')->findOrFail([2, 3]));
        $this->assertSame('a', DB::table('nodes')->findOrFail(2)['name']);
        $this->assertNull(DB::table('nodes')->where('id', 99)->value('name'));
        $this->assertSame('REX', GapPet::query()->where('id', 1)->soleValue('name'));
        $this->assertSame('Rex', DB::table('pets')->where('id', 1)->soleValue('pets.name'));

        try {
            DB::table('nodes')->findOrFail([98, 99]);
            $this->fail('missing ids must throw');
        } catch (ModelNotFoundException $e) {
            $this->assertSame('No query results for model [records].', $e->getMessage());
        }

        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('No query results for model ['.GapPet::class.'].');
        GapPet::query()->findOrFail([98]);
    }

    public function test_write_guards(): void
    {
        $this->seed();

        $this->assertTrue(DB::table('nodes')->insert([]));
        $this->assertSame(0, DB::table('nodes')->insertOrIgnore([]));
        $this->assertSame(0, DB::table('nodes')->upsert([], 'id'));
        $this->assertSame(0, DB::table('nodes')->update([]));

        // Expressions as values on insert and on upsert updates.
        DB::table('nodes')->insert(['id' => 10, 'name' => new Expression("'expr'"), 'n' => 1]);
        $this->assertSame('expr', DB::table('nodes')->where('id', 10)->value('name'));
        DB::table('nodes')->upsert(['id' => 10, 'name' => 'x', 'n' => 1], ['id'], ['name' => 'fixed', 'n' => new Expression('7')]);
        $row = DB::table('nodes')->where('id', 10)->first();
        $this->assertSame(['fixed', 7], [$row['name'], (int) $row['n']]);

        try {
            DB::table('nodes')->insert([['id' => 11], 'not a row']);
            $this->fail('rows must be arrays');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Every inserted row must be an array of column => value.', $e->getMessage());
        }

        try {
            DB::table('nodes')->increment('n', '1');
            $this->fail('string amount');
        } catch (\TypeError|\InvalidArgumentException $e) {
            $this->assertStringContainsString('', $e->getMessage());
        }

        try {
            DB::table('nodes')->incrementEach(['n' => 'x']);
            $this->fail('non-numeric amount');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Non-numeric value passed to increment/decrement for [n].', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Increment/decrement amount must be finite.');
        DB::table('nodes')->incrementEach(['n' => INF]);
    }

    public function test_chunking_guards_and_early_exit(): void
    {
        $this->seed();

        foreach (['chunk', 'chunkById', 'orderedChunkById'] as $method) {
            try {
                DB::table('nodes')->{$method}(0, fn () => true);
                $this->fail($method);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('The chunk size must be at least 1.', $e->getMessage());
            }
        }

        foreach (['lazy', 'lazyById'] as $method) {
            try {
                DB::table('nodes')->{$method}(0);
                $this->fail($method);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('The chunk size must be at least 1.', $e->getMessage());
            }
        }

        // A model query is ordered by its key automatically.
        $names = [];
        GapNode::query()->withTrashed()->chunk(2, function (Collection $nodes) use (&$names): void {
            foreach ($nodes as $node) {
                $names[] = $node->name;
            }
        });
        $this->assertSame(['root', 'a', 'b', 'a1', 'gone'], $names);

        // Returning false stops chunkById.
        $pages = 0;
        $this->assertFalse(DB::table('nodes')->chunkById(2, function () use (&$pages): bool {
            $pages++;

            return false;
        }));
        $this->assertSame(1, $pages);

        // each() stops on false.
        $seen = 0;
        $this->assertFalse(DB::table('nodes')->orderBy('id')->each(function () use (&$seen): bool {
            return ++$seen < 2;
        }));
        $this->assertSame(2, $seen);

        // A limit of 0 yields no page.
        $pages = 0;
        DB::table('nodes')->orderBy('id')->limit(0)->chunk(2, function () use (&$pages): void {
            $pages++;
        });
        $this->assertSame(0, $pages);

        // chunkById over DTO objects reads the key from the object.
        $ids = [];
        DB::table('nodes')->asClass(GapNodeDto::class)->chunkById(2, function ($rows) use (&$ids): void {
            foreach ($rows as $row) {
                $ids[] = $row->id;
            }
        });
        $this->assertSame([1, 2, 3, 4, 5], array_map('intval', $ids));

        // The key column must be in the result.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('column is not present in the query result');
        DB::table('nodes')->select('name')->chunkById(2, fn () => true);
    }

    public function test_where_belongs_to_where_key_not_and_dynamic_calls(): void
    {
        $this->seed();

        $this->assertSame([1, 2], $this->ids(GapPet::query()->whereBelongsTo(GapOwner::find(1), 'owner')));
        $this->assertSame([], $this->ids(GapPet::query()->whereBelongsTo(GapOwner::class, 'owner')));
        $this->assertSame([2], $this->ids(GapPet::query()->whereKeyNot(1)));
        $this->assertSame([], $this->ids(GapPet::query()->whereKeyNot([1, 2])));

        // Dynamic where and local scopes through __call.
        $this->assertSame([2], $this->ids(GapPet::query()->whereName('Tom')));
        $this->assertSame([1], $this->ids(GapPet::query()->named('Rex')));
        $this->assertSame([1, 2], $this->ids(GapPet::query()->noop()));

        $this->expectException(\BadMethodCallException::class);
        DB::table('pets')->definitelyNotAMethod();
    }

    public function test_has_validation_and_relation_query_errors(): void
    {
        $this->seed();

        try {
            GapOwner::query()->has('pets', 'like', 1);
            $this->fail('invalid operator');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Invalid has() operator [like].', $e->getMessage());
        }

        try {
            DB::table('owners')->whereHas('pets');
            $this->fail('no model');
        } catch (\RuntimeException $e) {
            $this->assertSame('Relationship queries require a model query.', $e->getMessage());
        }

        try {
            GapPet::query()->whereHas('morphOwner');
            $this->fail('morphTo');
        } catch (\RuntimeException $e) {
            $this->assertSame('whereHas()/withCount() do not support MorphTo relations.', $e->getMessage());
        }

        try {
            (new GapPet())->morphOwner()->getQuery();
            $this->fail('morphTo query');
        } catch (\RuntimeException $e) {
            $this->assertSame('MorphTo relations do not support query constraints.', $e->getMessage());
        }
    }

    public function test_self_referencing_existence_rewrites_every_reference(): void
    {
        $this->seed();

        // Self relation: the inner "nodes" becomes an alias; column wheres,
        // nested wheres and joins that name "nodes." are rewritten.
        $query = GapNode::query()->whereHas('children', function (Builder $q): void {
            $q->whereColumn('nodes.id', '>', 'nodes.parent_id')
                ->where(fn (Builder $n) => $n->where('nodes.n', '>', 1)->orWhere('nodes.name', 'zzz'))
                ->join('nodes as other', fn (JoinClause $j) => $j->on('other.id', '=', 'nodes.parent_id')->where('nodes.n', '>', 0));
        });
        $sql = $query->toSql();
        $this->assertStringContainsString($this->quoted('"ryra_reserved_0"."id" > "ryra_reserved_0"."parent_id"'), $sql);
        $this->assertStringContainsString($this->quoted('("ryra_reserved_0"."n" > ? or "ryra_reserved_0"."name" = ?)'), $sql);
        $this->assertStringContainsString($this->quoted('on "other"."id" = "ryra_reserved_0"."parent_id" and "ryra_reserved_0"."n" > ?'), $sql);
        $this->assertSame([1, 2], $this->ids($query));

        // The outer query may be aliased too.
        $aliased = GapPlainNode::query()->from('nodes as outer_n')->whereHas('children');
        $this->assertSame($this->quoted('select * from "nodes" as "outer_n" where exists (select "nodes"."id" from "nodes" where "nodes"."parent_id" = "outer_n"."id")'), $aliased->toSql());
        $this->assertSame([1, 2], $aliased->orderBy('outer_n.id')->pluck('outer_n.id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_to_raw_sql_inlines_every_binding_type_and_clone_without(): void
    {
        $query = DB::table('nodes')
            ->where('name', "O'Brien")
            ->where('n', 3)
            ->where('n', '>', 1.5)
            ->whereRaw('a = ? and b = ? and c = ? and d = ?', [true, false, null, new \DateTimeImmutable('2024-01-02 03:04:05')]);

        $this->assertSame($this->quoted(
            'select * from "nodes" where "name" = '.DB::connection()->pdo()->quote("O'Brien")
            .' and "n" = 3 and "n" > 1.5 and a = 1 and b = 0 and c = null and d = \'2024-01-02 03:04:05\''
        ), $query->toRawSql());
        $this->assertSame($this->quoted('select * from "nodes" where x = ? and y = ?'), DB::table('nodes')->whereRaw('x = ? and y = ?', [])->toRawSql());

        $clone = (clone $query)->orderBy('id')->limit(3)->distinct()->select('id');
        $bare = $clone->cloneWithout(['columns', 'distinct', 'wheres', 'orders', 'limit', 'bindings', 'whereBindingsOverride', 'dtoRelations']);
        $this->assertSame($this->quoted('select * from "nodes"'), $bare->toSql());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown query builder property [customProperty].');
        $clone->cloneWithout(['customProperty']);
    }

    public function test_dto_columns_for_a_missing_class_select_everything(): void
    {
        $this->seed();

        try {
            DB::table('nodes')->asClass(GapNodeDto::class, ['parent' => GapNodeDto::class])->get();
            $this->fail('relations need a model');
        } catch (\RuntimeException $e) {
            $this->assertSame('asClass() relations require a model query, not DB::table().', $e->getMessage());
        }
    }

    /* ------------------------------------------------------------------
     * Grammar: base-grammar paths no shipped dialect reaches
     * ---------------------------------------------------------------- */

    public function test_base_grammar_defaults_for_custom_dialects(): void
    {
        $grammar = new class ('custom') extends Grammar {
            protected function wrapValue(string $value): string
            {
                return '"'.$value.'"';
            }
        };
        $builder = new Builder(new Connection(['driver' => 'sqlite', 'name' => 'x', 'server_version' => '3']));

        $where = ['type' => 'like', 'column' => 'name', 'not' => true, 'boolean' => 'and'];
        $this->assertSame('"name" not like ?', $grammar->whereClauses([$where]));
        $this->assertSame([
            'select 1 as found from information_schema.tables where table_name = ?',
            ['users'],
        ], $grammar->compileTableExists('users'));

        [$sql, $bindings] = $grammar->compileUpsert($builder->from('t'), [['id' => 1, 'v' => 2]], ['id'], ['v', 'w' => new Expression('1'), 'z' => 5]);
        $this->assertSame('insert into "t" ("id", "v") values (?, ?) on conflict ("id") do update set "v" = excluded."v", "w" = 1, "z" = ?', $sql);
        $this->assertSame([1, 2, 5], $bindings);

        foreach ([
            'JSON where clauses' => fn () => $grammar->whereClauses([['type' => 'json_contains', 'column' => 'c', 'value' => 1, 'not' => false, 'path' => null, 'boolean' => 'and']]),
            'JSON where clauses ' => fn () => $grammar->whereClauses([['type' => 'json_length', 'column' => 'c', 'operator' => '=', 'value' => 1, 'path' => null, 'boolean' => 'and']]),
            'JSON where clauses  ' => fn () => $grammar->whereClauses([['type' => 'json_overlaps', 'column' => 'c', 'value' => [1], 'not' => false, 'boolean' => 'and']]),
            'insertOrIgnore()' => fn () => $grammar->compileInsertOrIgnore($builder, [['a' => 1]]),
            'insertOrIgnoreUsing()' => fn () => $grammar->compileInsertOrIgnoreUsing($builder, ['a'], 'select 1'),
        ] as $feature => $call) {
            try {
                $call();
                $this->fail(trim($feature));
            } catch (\RuntimeException $e) {
                $this->assertSame(trim($feature).' is not supported by the [custom] grammar.', $e->getMessage());
            }
        }

        // A where that compiles to nothing is skipped.
        $skipping = new class ('custom') extends Grammar {
            protected function compileWhere(array $where): string
            {
                return $where['type'] === 'raw' && $where['sql'] === '' ? '' : parent::compileWhere($where);
            }
        };
        $this->assertSame('a = 1', $skipping->whereClauses([
            ['type' => 'raw', 'sql' => '', 'boolean' => 'and'],
            ['type' => 'raw', 'sql' => 'a = 1', 'boolean' => 'or'],
        ]));
    }

    public function test_operator_whitelist_rejects_non_strings(): void
    {
        $this->assertFalse(Operators::isValid(5));
        $this->assertFalse(Operators::isValid('drop'));
        $this->assertTrue(Operators::isValid('NOT  LIKE'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Illegal operator: operators must be strings.');
        Operators::validate(['=']);
    }

    /* ------------------------------------------------------------------
     * Model
     * ---------------------------------------------------------------- */

    public function test_model_guards_and_error_paths(): void
    {
        $this->seed();

        try {
            GapOwner::addGlobalScope('named');
            $this->fail('scope without implementation');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('A global scope implementation is required for [named].', $e->getMessage());
        }

        $this->assertSame('REX', GapPet::find(1, ['name'])->name);
        $this->assertNull(GapPet::find(1, 'name')->id);

        try {
            GapPet::query()->where('id', 99)->firstOrFail();
            $this->fail('firstOrFail');
        } catch (ModelNotFoundException $e) {
            $this->assertSame('No query results for model ['.GapPet::class.'].', $e->getMessage());
        }

        $this->expectException(ModelNotFoundException::class);
        GapPet::where('id', 99)->firstOrFail();
    }

    public function test_model_static_first_or_fail_and_destroy_empty(): void
    {
        $this->seed();

        $this->assertSame(0, GapPet::destroy([]));
        $this->assertSame('REX', GapPet::firstOrFail()->name);

        DB::table('pets')->delete();
        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('No query results for model ['.GapPet::class.'].');
        GapPet::firstOrFail();
    }

    public function test_guarded_models_and_mass_assignment_exception(): void
    {
        $guarded = new GapGuardedPet(['name' => 'Rex', 'id' => 9, 'owner_id' => 1]);
        $this->assertSame(['name' => 'Rex', 'owner_id' => 1], $guarded->getAttributes());

        $exception = new MassAssignmentException('secret');
        $this->assertSame('Attribute [secret] is not mass assignable.', $exception->getMessage());
    }

    public function test_relation_method_detection_and_non_relation_methods(): void
    {
        $owner = new GapOwner(['name' => 'x']);

        // An untyped method returning something that is not a relation.
        $this->assertNull($owner->untypedHelper);
        // A method with a builtin return type is never called.
        $this->assertNull($owner->intHelper);
        // Unknown names.
        $this->assertNull($owner->nothingHere);
    }

    public function test_original_equivalence_for_arrays_dates_and_enums(): void
    {
        $this->seed();
        $stamp = GapStamp::create(['at' => new \DateTimeImmutable('2024-01-01 10:00:00')]);
        $this->assertSame('2024-01-01 10:00:00', DB::table('stamps')->where('id', $stamp->id)->value('at'));

        // An equal DateTime does not make the model dirty.
        $stamp->at = new \DateTimeImmutable('2024-01-01 10:00:00');
        $this->assertFalse($stamp->isDirty('at'));
        $stamp->at = new \DateTime('2024-01-01 11:00:00');
        $this->assertTrue($stamp->isDirty('at'));
        $this->assertInstanceOf(\DateTimeImmutable::class, $stamp->at);

        // Enums are stored by value (backed) or name (pure).
        $model = new GapStamp();
        $model->setAttribute('kind', GapPureKind::Alpha);
        $model->setAttribute('size', GapBackedSize::Large);
        $this->assertSame(['kind' => 'Alpha', 'size' => 'L'], $model->getAttributes());

        // Arrays compare by their JSON form.
        $array = new GapStamp();
        $array->setRawAttributes(['tags' => ['a', 'b']], true);
        $array->setRawAttributes(['tags' => ['a', 'b']]);
        $this->assertFalse($array->isDirty('tags'));
        $array->setRawAttributes(['tags' => ['b', 'a']]);
        $this->assertTrue($array->isDirty('tags'));

        // Values of different types that are not numeric are different.
        $mixed = new GapStamp();
        $mixed->setRawAttributes(['x' => 'a'], true);
        $mixed->setRawAttributes(['x' => ['a']]);
        $this->assertTrue($mixed->isDirty('x'));
    }

    public function test_serialization_of_accessors_relations_and_values(): void
    {
        $this->seed();

        $pet = GapPet::find(1);
        $pet->setRelation('owner', GapOwner::find(1));
        $pet->setRelation('meta', ['k' => 'v']);
        $pet->setRelation('nothing', null);

        $array = $pet->toArray();
        $this->assertSame('REX', $array['name']);
        $this->assertSame('O1', $array['owner']['name']);
        $this->assertSame(['k' => 'v'], $array['meta']);
        $this->assertNull($array['nothing']);

        $values = new GapStamp();
        $values->setRawAttributes(['at' => '2024-05-06 07:08:09']);
        $values->setRelation('enum', GapBackedSize::Large);
        $values->setRelation('pure', GapPureKind::Alpha);
        $values->setRelation('date', new \DateTimeImmutable('2020-01-02 03:04:05'));
        $values->setRelation('list', new Collection([GapOwner::find(2)]));
        $values->setRelation('obj', new \ArrayObject([1]));

        $array = $values->toArray();
        $this->assertSame('2024-05-06 07:08:09', $array['at']);
        $this->assertSame('2020-01-02 03:04:05', $array['date']);
        $this->assertSame('L', $array['enum']);
        $this->assertSame('Alpha', $array['pure']);
        $this->assertSame('O2', $array['list'][0]['name']);

        $json = json_decode($values->toJson(), true);
        $this->assertSame('2024-05-06 07:08:09', $json['at']);

        $serialize = new \ReflectionMethod(Model::class, 'serializeValue');
        $this->assertSame('L', $serialize->invoke($values, GapBackedSize::Large));
        $this->assertSame('Alpha', $serialize->invoke($values, GapPureKind::Alpha));
        $this->assertSame('2020-01-02 03:04:05', $serialize->invoke($values, new \DateTimeImmutable('2020-01-02 03:04:05')));
        $this->assertSame([['id' => 2, 'name' => 'O2']], array_map(fn ($r) => ['id' => (int) $r['id'], 'name' => $r['name']], $serialize->invoke($values, new Collection([GapOwner::find(2)]))));
        $this->assertSame('O2', $serialize->invoke($values, GapOwner::find(2))['name']);
        $this->assertInstanceOf(\ArrayObject::class, $serialize->invoke($values, new \ArrayObject([1])));
        $this->assertSame(5, $serialize->invoke($values, 5));
    }

    public function test_default_pivot_table_name_load_and_eager_guards(): void
    {
        $this->seed();

        $relation = (new GapOwner())->belongsToMany(GapTag::class);
        $this->assertSame('gap_owner_gap_tag', $relation->getPivotTable());
        $this->assertSame('gap_owner_gap_tag', (new GapTag())->belongsToMany(GapOwner::class)->getPivotTable());

        $owner = GapOwner::find(1);
        $this->assertSame($owner, $owner->load('pets'));
        $this->assertTrue($owner->relationLoaded('pets'));
        $this->assertCount(2, $owner->pets);

        Model::eagerLoadRelations([], ['pets']);
        Model::eagerLoadRelations([$owner], []);
        Model::eagerLoadDtoRelations([], ['pets'], [], new GapOwner());
        $this->assertCount(2, $owner->pets);
    }

    public function test_dto_eager_loading_errors_and_nested_relations(): void
    {
        $this->seed();

        $owners = GapOwner::query()->asClass(GapOwnerDto::class, ['pets' => GapPetDto::class, 'pets.vets' => GapVetDto::class])->orderBy('id')->get();
        $this->assertSame(['Rex', 'Tom'], array_map(fn ($p) => $p->name, $owners[0]->pets));
        $this->assertSame(['Dr A'], array_map(fn ($v) => $v->name, $owners[0]->pets[0]->vets));
        $this->assertSame([], $owners[0]->pets[1]->vets);
        $this->assertSame([], $owners[1]->pets);

        $pets = GapPet::query()->asClass(GapPetDto::class, ['owner' => GapOwnerDto::class])->orderBy('id')->get();
        $this->assertSame('O1', $pets[0]->owner->name);

        foreach ([
            'asClass() does not support MorphTo relations.' => fn () => GapPet::query()->asClass(GapPetDto::class, ['morphOwner' => GapOwnerDto::class])->get(),
            'asClass() supports HasOne, HasMany, BelongsTo, MorphOne and MorphMany relations only; [tags] is not supported.' => fn () => GapOwner::query()->asClass(GapOwnerDto::class, ['tags' => GapPetDto::class])->get(),
            'Missing DTO class for relation [pets.vets].' => fn () => GapOwner::query()->asClass(GapOwnerDto::class, ['pets' => GapPetDto::class, 'pets.vets' => null])->get(),
            'DTO '.GapNoRelationDto::class.' must declare a public $pets property for the relation.' => fn () => GapOwner::query()->asClass(GapNoRelationDto::class, ['pets' => GapPetDto::class])->get(),
        ] as $message => $call) {
            try {
                $call();
                $this->fail($message);
            } catch (\RuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_save_delete_and_restore_edge_cases(): void
    {
        $this->seed();

        // An "updating" listener that reverts the change leaves nothing to write.
        $dispatcher = new EventDispatcher();
        $dispatcher->listen('model:'.GapStamp::class.'.updating', function (GapStamp $model): void {
            $model->syncOriginal();
        });
        Model::setEventDispatcher($dispatcher);

        $stamp = GapStamp::create(['at' => '2024-01-01 00:00:00']);
        $stamp->at = '2025-01-01 00:00:00';
        $this->assertTrue($stamp->save());
        $this->assertSame('2024-01-01 00:00:00', DB::table('stamps')->where('id', $stamp->id)->value('at'));
        Model::unsetEventDispatcher();

        // Models without their key cannot be deleted.
        $keyless = GapPet::newFromBuilder(['name' => 'no key']);
        $this->assertFalse($keyless->delete());
        $this->assertFalse(GapNode::newFromBuilder(['name' => 'no key'])->delete());

        // Models that do not exist.
        $this->assertFalse((new GapPet())->delete());
        $this->assertFalse((new GapNode())->forceDelete());
        $this->assertFalse((new GapNode())->restore());
        $this->assertFalse(GapPet::find(1)->restore(), 'restore() without soft deletes');
    }

    /* ------------------------------------------------------------------
     * Relations
     * ---------------------------------------------------------------- */

    public function test_relations_of_a_parent_without_key_value(): void
    {
        $orphan = new GapPet(['name' => 'x']);
        $this->assertNull($orphan->owner);
        $this->assertNull((new GapOwner())->firstPet);
        $this->assertCount(0, (new GapOwner())->pets);
        $this->assertCount(0, (new GapOwner())->tags);
        $this->assertCount(0, (new GapOwner())->vets);
        $this->assertCount(0, (new GapOwner())->notes);
        $this->assertInstanceOf(HasOne::class, (new GapOwner())->firstPet());
        $this->assertInstanceOf(BelongsTo::class, $orphan->owner());
        $this->assertInstanceOf(HasMany::class, (new GapOwner())->pets());
        $this->assertInstanceOf(HasManyThrough::class, (new GapOwner())->vets());
        $this->assertInstanceOf(MorphMany::class, (new GapOwner())->notes());
        $this->assertInstanceOf(MorphTo::class, $orphan->morphOwner());
    }

    public function test_belongs_to_many_with_string_keys_attach_forms_and_sync_comparison(): void
    {
        $this->seed();
        $owner = GapStringOwner::query()->where('id', 1)->first();
        $relation = $owner->tags();
        $this->assertSame($relation, $relation->withPivot('note')->withPivot('note'));

        $relation->attach([1 => ['note' => 'one'], 2 => ['note' => 'two']]);
        $this->assertSame(['one', 'two'], DB::table('owner_tag')->orderBy('tag_id')->pluck('note')->all());
        $this->assertSame('1', (string) DB::table('owner_tag')->value('owner_id'));

        // String parent keys go through a bound IN list (not inlined integers).
        $eager = GapStringOwner::with('tags')->get();
        $this->assertSame(['t1', 't2'], $eager[0]->tags->sortBy('id')->pluck('name')->values()->all());
        $this->assertSame('one', $eager[0]->tags->sortBy('id')->first()->pivot['note']);

        // sync(): unchanged pivot values (string vs int) are not "updated".
        $result = $owner->tags()->sync([1 => ['note' => 'one'], 2 => ['note' => 'changed']]);
        $this->assertSame([], $result['attached']);
        $this->assertSame([2], $result['updated']);
        $result = $owner->tags()->sync([1 => ['note' => 'one']]);
        $this->assertSame([2], $result['detached']);
        $this->assertSame([], $result['updated']);
    }

    public function test_has_many_through_with_duplicate_and_null_keys(): void
    {
        $this->seed();
        DB::table('vets')->insert(['id' => 2, 'pet_id' => 2, 'name' => 'Dr B']);

        $owners = GapOwner::with('vets')->orderBy('id')->get();
        $this->assertSame(['Dr A', 'Dr B'], $owners[0]->vets->sortBy('id')->pluck('name')->values()->all());
        $this->assertCount(0, $owners[1]->vets);

        // An owner model without id in a batch is skipped.
        $models = [GapOwner::find(1), new GapOwner(['name' => 'new'])];
        Model::eagerLoadRelations($models, ['vets']);
        $this->assertCount(2, $models[0]->vets);
        $this->assertCount(0, $models[1]->vets);
    }

    /* ------------------------------------------------------------------
     * Connection / DB / manager
     * ---------------------------------------------------------------- */

    public function test_connection_raw_write_helpers_listeners_and_binding_types(): void
    {
        $this->seed();
        $connection = DB::connection();
        $heard = [];
        $connection->listen(function (string $sql, array $bindings, float $time) use (&$heard): void {
            $heard[] = [$sql, $bindings];
        });

        $nodes = $this->quoted('"nodes"');
        $this->assertTrue($connection->insert('insert into '.$nodes.' (id, name, n) values (?, ?, ?)', [20, 'raw', 1]));
        $this->assertSame(1, $connection->update('update '.$nodes.' set n = ? where id = ?', [2, 20]));
        $this->assertSame(1, $connection->delete('delete from '.$nodes.' where id = ?', [20]));
        $this->assertCount(3, $heard);
        $this->assertSame([20, 'raw', 1], $heard[0][1]);

        // DateTime and enum bindings are converted.
        DB::table('stamps')->insert(['id' => 2, 'at' => new \DateTimeImmutable('2024-03-04 05:06:07'), 'updated_at' => null, 'created_at' => null]);
        $this->assertSame('2024-03-04 05:06:07', DB::table('stamps')->where('id', 2)->value('at'));
        $this->assertSame(1, DB::table('nodes')->where('name', GapBackedSize::Root)->count());

        try {
            $connection->unprepared('this is not sql');
            $this->fail('unprepared error');
        } catch (QueryException $e) {
            $this->assertSame('this is not sql', $e->sql);
        }

        $connection->enableQueryLog();
        $connection->unprepared('select 1');
        $this->assertSame('select 1', $connection->getQueryLog()[0]['query']);
        $connection->disableQueryLog();
    }

    public function test_ping_reports_a_broken_connection(): void
    {
        $connection = new Connection(['driver' => 'sqlite', 'name' => 'broken', 'database' => '/nonexistent/dir/db.sqlite']);
        $this->assertFalse($connection->ping());
        $this->assertTrue(DB::connection()->ping());
    }

    public function test_unsupported_driver_and_mysql_socket_dsn(): void
    {
        try {
            (new Connection(['driver' => 'mongodb', 'name' => 'm']))->pdo();
            $this->fail('mongodb is not a PDO driver');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unsupported database driver [mongodb].', $e->getMessage());
        }

        // The socket DSN is used (and fails: there is no local socket).
        try {
            (new Connection(['driver' => 'mysql', 'name' => 's', 'unix_socket' => '/nonexistent/mysqld.sock', 'database' => 'x']))->pdo();
            $this->fail('socket must not exist');
        } catch (\PDOException $e) {
            $this->assertMatchesRegularExpression('/No such file|2002/i', $e->getMessage());
        }
    }

    public function test_commit_failures_roll_back_and_are_reported(): void
    {
        $driver = $this->driver();

        if ($driver === 'mysql') {
            $this->markTestSkipped('InnoDB checks every constraint immediately: a COMMIT itself cannot fail with a constraint error on MySQL/MariaDB.');
        }

        // A deferred constraint is only checked at COMMIT.
        if ($driver === 'pgsql') {
            DB::statement('CREATE TABLE parents (id INT PRIMARY KEY)');
            DB::statement('CREATE TABLE children (id INT PRIMARY KEY, parent_id INT REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)');
        } else {
            DB::addConnection('fk', ['foreign_key_constraints' => true] + static::connectionConfigFor());
            DB::setDefault('fk');
            DB::statement('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
            DB::statement('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)');
        }

        $connection = DB::connection();
        $attempts = 0;

        try {
            $connection->transaction(function (Connection $c) use (&$attempts): void {
                $attempts++;
                $c->table('children')->insert(['id' => 1, 'parent_id' => 42]);
            }, 3);
            $this->fail('COMMIT must fail');
        } catch (QueryException $e) {
            $this->assertSame('COMMIT', $e->sql);
        }

        $this->assertSame(1, $attempts, 'a constraint violation is not retried');
        $this->assertFalse($connection->inTransaction());
        $this->assertFalse($connection->pdo()->inTransaction());
        $this->assertSame(0, $connection->table('children')->count());
    }

    public function test_serialization_failure_at_commit_is_retried_on_postgres(): void
    {
        if ($this->driver() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL can raise SQLSTATE 40001 from a deferred trigger at COMMIT.');
        }

        // A deferred constraint trigger that fails the first COMMIT with a
        // serialization failure (a sequence is not rolled back).
        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE commit_fail;
            CREATE TABLE ledger (id INT);
            CREATE FUNCTION fail_first_commit() RETURNS trigger AS $$
            BEGIN
                IF nextval('commit_fail') = 1 THEN
                    RAISE EXCEPTION 'could not serialize access' USING ERRCODE = '40001';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE CONSTRAINT TRIGGER ledger_commit AFTER INSERT ON ledger
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fail_first_commit();
        SQL);

        $attempts = 0;
        DB::connection()->transaction(function (Connection $c) use (&$attempts): void {
            $attempts++;
            $c->table('ledger')->insert(['id' => $attempts]);
        }, 3);

        $this->assertSame(2, $attempts);
        $this->assertSame([2], DB::table('ledger')->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_driver_specific_connection_options(): void
    {
        $driver = $this->driver();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP SCHEMA IF EXISTS app_one CASCADE; CREATE SCHEMA app_one');
            DB::statement('CREATE TABLE app_one.only_here (id INT)');
            DB::addConnection('schema', ['schema' => 'app_one, public'] + static::connectionConfigFor());
            $this->assertTrue(DB::connection('schema')->hasTable('only_here'));
            $this->assertSame('app_one, public', DB::connection('schema')->selectOne('show search_path')['search_path']);
            DB::purge('schema');
            DB::unprepared('DROP SCHEMA app_one CASCADE');

            return;
        }

        if ($driver === 'mysql') {
            // Every MySQL option is a DSN/PDO attribute (covered by connecting).
            DB::addConnection('opts', ['charset' => 'utf8mb4', 'emulate_prepares' => true] + static::connectionConfigFor());
            $this->assertSame('utf8mb4', DB::connection('opts')->selectOne('select @@character_set_client as c')['c']);
            $this->assertSame('1', (string) DB::connection('opts')->selectOne('select ? as v', [1])['v']);

            return;
        }

        $file = sys_get_temp_dir().'/ryra_pragmas_'.getmypid().'.sqlite';
        @unlink($file);
        DB::addConnection('pragmas', [
            'driver' => 'sqlite',
            'database' => $file,
            'foreign_key_constraints' => false,
            'busy_timeout' => 1234,
            'journal_mode' => 'wal',
            'synchronous' => 'normal',
        ]);
        $c = DB::connection('pragmas');
        $this->assertSame(0, (int) $c->selectOne('PRAGMA foreign_keys')['foreign_keys']);
        $this->assertSame(1234, (int) $c->selectOne('PRAGMA busy_timeout')['timeout']);
        $this->assertSame('wal', strtolower((string) $c->selectOne('PRAGMA journal_mode')['journal_mode']));
        $this->assertSame(1, (int) $c->selectOne('PRAGMA synchronous')['synchronous']);
        DB::purge('pragmas');
        @unlink($file);
        @unlink($file.'-wal');
        @unlink($file.'-shm');
    }

    public function test_db_default_resolution_and_manager_delegation(): void
    {
        $config = static::connectionConfigFor();

        // No default: the first configured connection is used.
        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        DB::addConnection('first', $config);
        $this->assertSame('first', DB::connection()->getName());

        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        try {
            DB::connection();
            $this->fail('nothing configured');
        } catch (\RuntimeException $e) {
            $this->assertSame('No database connection has been configured.', $e->getMessage());
        }

        $manager = new DatabaseManager();
        $manager->addConnection('m1', $config);
        $manager->addConnection('m2', $config);
        $this->assertSame($manager, $manager->setDefaultConnection('m2'));
        $this->assertSame('m2', $manager->getDefaultConnection());
        $this->assertSame('m1', $manager->connection('m1')->getName());
        $this->assertSame($config['driver'], $manager->getConfig('m1')['driver']);

        $c = $manager->connection('m1');
        $c->pdo();
        $manager->disconnect();
        $this->assertNotSame($c, $manager->connection('m1'));
    }

    /* ------------------------------------------------------------------
     * Support
     * ---------------------------------------------------------------- */

    public function test_portable_table_rejects_unknown_types_modifiers_and_drivers(): void
    {
        foreach ([
            'Unknown column type [blob].' => ['x' => 'blob'],
            'Unknown column modifier [unsigned].' => ['x' => 'int|unsigned'],
        ] as $message => $columns) {
            try {
                PortableTable::compile(DB::connection(), 'bad', $columns);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported database driver: sqlsrv');
        PortableTable::compile(new Connection(['driver' => 'sqlsrv', 'name' => 'x']), 'bad', ['id' => 'id']);
    }

    public function test_as_date_time_cast_accepts_every_date_type(): void
    {
        $cast = new AsDateTime();
        $model = new GapStamp();
        $immutable = new \DateTimeImmutable('2024-01-01 00:00:00');

        $this->assertSame($immutable, $cast->get($model, 'at', $immutable, []));
        $fromMutable = $cast->get($model, 'at', new \DateTime('2024-01-01 00:00:00'), []);
        $this->assertInstanceOf(\DateTimeImmutable::class, $fromMutable);
        $this->assertSame('2024-01-01 00:00:00', $fromMutable->format('Y-m-d H:i:s'));
        $this->assertSame('2024-01-01 00:00:00', $cast->get($model, 'at', '2024-01-01 00:00:00', [])->format('Y-m-d H:i:s'));
        $this->assertSame('x', $cast->set($model, 'at', 'x', []));
    }
}

enum GapPureKind
{
    case Alpha;
}

enum GapBackedSize: string
{
    case Large = 'L';
    case Root = 'root';
}

#[Table('nodes')]
#[SoftDeletes]
class GapNode extends Model
{
    public function children(): HasMany
    {
        return $this->hasMany(GapNode::class, 'parent_id');
    }
}

#[Table('nodes')]
class GapPlainNode extends Model
{
    public function children(): HasMany
    {
        return $this->hasMany(GapPlainNode::class, 'parent_id');
    }
}

#[Table('owners')]
#[Fillable(['name'])]
class GapOwner extends Model
{
    public function pets(): HasMany
    {
        return $this->hasMany(GapPet::class, 'owner_id');
    }

    public function firstPet(): HasOne
    {
        return $this->hasOne(GapPet::class, 'owner_id');
    }

    public function vets(): HasManyThrough
    {
        return $this->hasManyThrough(GapVet::class, GapPet::class, 'owner_id', 'pet_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(GapTag::class, 'owner_tag', 'owner_id', 'tag_id');
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(GapPet::class, 'noteable');
    }

    public function untypedHelper()
    {
        return 'not a relation';
    }

    public function intHelper(): int
    {
        throw new \LogicException('must never be called');
    }
}

#[Table('owners')]
class GapStringOwner extends Model
{
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(GapTag::class, 'owner_tag', 'owner_id', 'tag_id')->withPivot('note');
    }

    public function getAttribute(string $key): mixed
    {
        $value = parent::getAttribute($key);

        // Simulate a string primary key (e.g. a UUID column).
        return $key === 'id' && $value !== null ? (string) $value : $value;
    }
}

#[Table('pets')]
#[Fillable(['name', 'owner_id'])]
class GapPet extends Model
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(GapOwner::class, 'owner_id');
    }

    public function vets(): HasMany
    {
        return $this->hasMany(GapVet::class, 'pet_id');
    }

    public function morphOwner(): MorphTo
    {
        return $this->morphTo('owner');
    }

    #[Accessor('name')]
    public function upperName(mixed $value): mixed
    {
        return is_string($value) ? strtoupper($value) : $value;
    }

    public function scopeNamed(Builder $query, string $name): Builder
    {
        return $query->where('name', $name);
    }

    public function scopeNoop(Builder $query): void
    {
    }
}

#[Table('pets')]
#[\Ryra\Core\Database\Attributes\Guarded(['id'])]
class GapGuardedPet extends Model
{
}

#[Table('vets')]
class GapVet extends Model
{
}

#[Table('tags')]
class GapTag extends Model
{
}

#[Table('stamps')]
#[Fillable(['at'])]
#[Timestamps]
#[Casts(['at' => AsDateTime::class])]
class GapStamp extends Model
{
}

final class GapNodeDto
{
    public int|string $id;

    public ?string $name = null;
}

final class GapOwnerDto
{
    public int|string $id;

    public string $name;

    /** @var list<GapPetDto> */
    public array $pets = [];
}

final class GapPetDto
{
    public int|string $id;

    public int|string|null $owner_id = null;

    public string $name;

    public ?GapOwnerDto $owner = null;

    /** @var list<GapVetDto> */
    public array $vets = [];
}

final class GapVetDto
{
    public int|string $id;

    public int|string|null $pet_id = null;

    public string $name;
}

final class GapNoRelationDto
{
    public int|string $id;

    public string $name;
}
