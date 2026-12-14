<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;
use Ryra\Core\Database\Query\Grammar;
use Ryra\Core\Database\Query\JoinClause;
use Ryra\Core\Database\Query\MySqlGrammar;
use Ryra\Core\Database\Query\PostgresGrammar;
use Ryra\Core\Database\Query\SqliteGrammar;

class GrammarTest extends TestCase
{
    private function builder(string $driver = 'sqlite'): Builder
    {
        return new Builder(new Connection(['driver' => $driver, 'name' => 'test']));
    }

    private function sql(Builder $builder): string
    {
        return $builder->toSql();
    }

    public function test_wrap_and_wrap_table_identifiers(): void
    {
        $mysql = new MySqlGrammar();
        $sqlite = new SqliteGrammar();
        $pgsql = new PostgresGrammar();

        $this->assertSame('`users`', $mysql->wrap('users'));
        $this->assertSame('"users"', $sqlite->wrap('users'));
        $this->assertSame('"users"."id"', $pgsql->wrap('users.id'));
        $this->assertSame('"users".*', $sqlite->wrap('users.*'));
        $this->assertSame('"users" as "u"', $sqlite->wrapTable('users as u'));
        $this->assertSame('count(*)', $sqlite->wrap('count(*)'));
        $this->assertSame('RAW SQL', $sqlite->wrap('RAW SQL'));
        $this->assertSame('(select 1)', $sqlite->wrapTable(new Expression('(select 1)')));
    }

    public function test_columnize_with_expression(): void
    {
        $grammar = new SqliteGrammar();

        $this->assertSame(
            '"id", count(*) as total',
            $grammar->columnize(['id', new Expression('count(*) as total')]),
        );
    }

    public function test_compile_select_basic(): void
    {
        $sql = $this->sql($this->builder()->from('users')->select(['id', 'name']));

        $this->assertSame('select "id", "name" from "users"', $sql);
    }

    public function test_distinct_with_columns(): void
    {
        $sql = $this->sql($this->builder()->from('users')->distinct('name'));

        $this->assertSame('select distinct "name" from "users"', $sql);
    }

    public function test_basic_where_types(): void
    {
        $builder = $this->builder()
            ->from('users')
            ->where('active', 1)
            ->whereIn('id', [1, 2])
            ->whereNull('deleted_at')
            ->whereNotNull('email')
            ->whereBetween('score', [10, 20])
            ->whereColumn('a', 'b')
            ->whereRaw('id > ?', [0]);

        $sql = $this->sql($builder);

        $this->assertSame(
            'select * from "users" where "active" = ? and "id" in (?, ?) and "deleted_at" is null '
            .'and "email" is not null and "score" between ? and ? and "a" = "b" and id > ?',
            $sql,
        );
        $this->assertSame([1, 1, 2, 10, 20, 0], $builder->getBindings());
    }

    public function test_empty_and_not_in(): void
    {
        $this->assertSame(
            'select * from "users" where 1 = 0',
            $this->sql($this->builder()->from('users')->whereIn('id', [])),
        );
        $this->assertSame(
            'select * from "users" where 1 = 1',
            $this->sql($this->builder()->from('users')->whereNotIn('id', [])),
        );
    }

    public function test_nested_where_and_not_group(): void
    {
        $builder = $this->builder()->from('users')->whereNot(function (Builder $query): void {
            $query->where('a', 1)->where('b', 2);
        });

        $this->assertSame(
            'select * from "users" where not ("a" = ? and "b" = ?)',
            $this->sql($builder),
        );
        $this->assertSame([1, 2], $builder->getBindings());
    }

    public function test_exists_where(): void
    {
        $builder = $this->builder()->from('users')->whereExists(function (Builder $query): void {
            $query->from('posts')->whereColumn('posts.user_id', 'users.id');
        });

        $this->assertSame(
            'select * from "users" where exists (select * from "posts" where "posts"."user_id" = "users"."id")',
            $this->sql($builder),
        );
    }

    public function test_like_driver_variants(): void
    {
        $mysql = $this->builder('mysql')->from('users')->whereLike('name', 'a%', true);
        $pgsql = $this->builder('pgsql')->from('users')->whereLike('name', 'a%', false);
        $sqlite = $this->builder('sqlite')->from('users')->whereNotLike('name', 'a%');

        $this->assertStringContainsString('`name` like binary ?', $this->sql($mysql));
        $this->assertStringContainsString('"name" ilike ?', $this->sql($pgsql));
        $this->assertStringContainsString('"name" not like ?', $this->sql($sqlite));
    }

    public function test_date_where_driver_variants(): void
    {
        $mysqlSql = $this->sql($this->builder('mysql')->from('users')->whereDate('created_at', '2024-01-01'));
        $pgsqlSql = $this->sql($this->builder('pgsql')->from('users')->whereDay('created_at', 15));
        $sqliteSql = $this->sql($this->builder('sqlite')->from('users')->whereTime('created_at', '10:00:00'));

        $this->assertStringContainsString('date(`created_at`) = ?', $mysqlSql);
        $this->assertStringContainsString('extract(day from "created_at") = ?', $pgsqlSql);
        $this->assertStringContainsString("strftime('%H:%M:%S', \"created_at\") = ?", $sqliteSql);
    }

    public function test_all_sqlite_date_where_types(): void
    {
        $this->assertStringContainsString(
            "strftime('%Y-%m-%d', \"created_at\") = ?",
            $this->sql($this->builder()->from('users')->whereDate('created_at', '2024-01-01')),
        );
        $this->assertStringContainsString(
            "cast(strftime('%d', \"created_at\") as integer) = ?",
            $this->sql($this->builder()->from('users')->whereDay('created_at', 1)),
        );
        $this->assertStringContainsString(
            "cast(strftime('%m', \"created_at\") as integer) = ?",
            $this->sql($this->builder()->from('users')->whereMonth('created_at', 1)),
        );
        $this->assertStringContainsString(
            "cast(strftime('%Y', \"created_at\") as integer) = ?",
            $this->sql($this->builder()->from('users')->whereYear('created_at', 2024)),
        );
    }

    public function test_integer_in_raw(): void
    {
        $builder = $this->builder()->from('users')->whereIntegerInRaw('id', ['1', '2', 'bad']);

        $this->assertSame('select * from "users" where "id" in (1, 2, 0)', $this->sql($builder));
        $this->assertSame([], $builder->getBindings());
    }

    public function test_in_subquery_and_subquery_where(): void
    {
        $inSql = $this->sql(
            $this->builder()
                ->from('users')
                ->whereIn('id', fn (Builder $query) => $query->from('posts')->select('user_id'))
        );

        $this->assertStringContainsString(
            '"id" in (select "user_id" from "posts")',
            $inSql,
        );

        $subSql = $this->sql(
            $this->builder()
                ->from('users')
                ->whereSub('id', '>', fn (Builder $query) => $query->from('users')->selectRaw('min(id)'))
        );

        $this->assertStringContainsString(
            '"id" > (select min(id) from "users")',
            $subSql,
        );
    }

    public function test_json_where_driver_variants(): void
    {
        $mysql = $this->builder('mysql')->from('users')->whereJsonContains('data', ['a']);
        $mysqlPath = $this->builder('mysql')->from('users')->whereJsonContains('data', 'a', 'and', false, 'tags');
        $pgsql = $this->builder('pgsql')->from('users')->whereJsonContains('data', ['a']);
        $sqliteScalar = $this->builder()->from('users')->whereJsonContains('data', 'a');
        $sqliteList = $this->builder()->from('users')->whereJsonContains('data', ['a', 'b']);

        $this->assertStringContainsString('json_contains(`data`, ?)', $this->sql($mysql));
        $this->assertStringContainsString('json_contains(`data`, ?, ?)', $this->sql($mysqlPath));
        $this->assertSame(['"a"', '$.tags'], $mysqlPath->getBindings());
        $this->assertStringContainsString('("data" @> ?::jsonb)', $this->sql($pgsql));
        $this->assertStringContainsString(
            'exists (select 1 from json_each("data") where json_each.value = ?)',
            $this->sql($sqliteScalar),
        );
        $this->assertStringContainsString(
            'exists (select 1 from json_each("data") where json_each.value in (?, ?))',
            $this->sql($sqliteList),
        );
    }

    public function test_json_length_and_overlaps(): void
    {
        $mysqlLength = $this->builder('mysql')->from('users')->whereJsonLength('data', 3);
        $pgsqlLength = $this->builder('pgsql')->from('users')->whereJsonLength('data', '>', 2);
        $sqliteLength = $this->builder()->from('users')->whereJsonLength('data', 3);

        $this->assertStringContainsString('json_length(`data`) = ?', $this->sql($mysqlLength));
        $this->assertStringContainsString('jsonb_array_length("data"::jsonb) > ?', $this->sql($pgsqlLength));
        $this->assertStringContainsString('json_array_length("data") = ?', $this->sql($sqliteLength));

        $mysqlOverlap = $this->builder('mysql')->from('users')->whereJsonOverlaps('data', [1, 2]);
        $pgsqlOverlap = $this->builder('pgsql')->from('users')->whereJsonOverlaps('data', [1, 2]);
        $sqliteOverlap = $this->builder()->from('users')->whereJsonOverlaps('data', [1, 2]);

        $this->assertStringContainsString('json_overlaps(`data`, ?)', $this->sql($mysqlOverlap));
        $this->assertStringContainsString('jsonb_array_elements("data"::jsonb)', $this->sql($pgsqlOverlap));
        $this->assertStringContainsString(
            'exists (select 1 from json_each("data") where json_each.value in (?, ?))',
            $this->sql($sqliteOverlap),
        );
    }

    public function test_fulltext_driver_variants(): void
    {
        $mysql = $this->builder('mysql')->from('posts')->whereFullText(['title', 'body'], 'laravel');
        $mysqlBool = $this->builder('mysql')->from('posts')->whereFullText('title', 'php', ['boolean' => true]);
        $pgsql = $this->builder('pgsql')->from('posts')->whereFullText('title', 'php');
        $sqlite = $this->builder()->from('posts')->whereFullText(['title', 'body'], 'php');

        $this->assertStringContainsString('match (`title`, `body`) against (?)', $this->sql($mysql));
        $this->assertStringContainsString('against (? in boolean mode)', $this->sql($mysqlBool));
        $this->assertStringContainsString('to_tsvector("title") @@ plainto_tsquery(?)', $this->sql($pgsql));
        $this->assertStringContainsString('("title" like ? or "body" like ?)', $this->sql($sqlite));
        $this->assertSame(['%php%', '%php%'], $sqlite->getBindings());
    }

    public function test_joins_compile(): void
    {
        $inner = $this->builder()->from('users')->join('posts', 'posts.user_id', '=', 'users.id');
        $this->assertStringContainsString(
            'join "posts" on "posts"."user_id" = "users"."id"',
            $this->sql($inner),
        );

        $joinWhere = $this->builder()->from('users')->joinWhere('posts', 'posts.user_id', '=', 5);
        $this->assertStringContainsString('join "posts" on "posts"."user_id" = ?', $this->sql($joinWhere));
        $this->assertSame([5], $joinWhere->getBindings());

        $cross = $this->builder()->from('users')->crossJoin('roles');
        $this->assertStringContainsString('cross join "roles"', $this->sql($cross));

        $joinSub = $this->builder()
            ->from('users')
            ->joinSub(
                fn (Builder $query) => $query->from('posts')->select('user_id')->where('title', 'x'),
                'p',
                'p.user_id',
                '=',
                'users.id',
            );

        $this->assertStringContainsString(
            'join (select "user_id" from "posts" where "title" = ?) as "p" on "p"."user_id" = "users"."id"',
            $this->sql($joinSub),
        );
        $this->assertSame(['x'], $joinSub->getBindings());
    }

    public function test_join_clause_to_array(): void
    {
        $clause = new JoinClause('posts', 'left');
        $clause->on('posts.user_id', '=', 'users.id')
            ->orOn('posts.owner_id', '=', 'users.id')
            ->where('posts.published', '=', 1);

        $array = $clause->toArray();

        $this->assertSame('posts', $array['table']);
        $this->assertSame('left', $array['type']);
        $this->assertCount(3, $array['wheres']);
        $this->assertSame([1], $array['bindings']);
    }

    public function test_group_having_order_limit_offset(): void
    {
        $builder = $this->builder()
            ->from('orders')
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->having('user_id', '>', 1)
            ->orderBy('user_id', 'desc')
            ->limit(10)
            ->offset(5);

        $this->assertSame(
            'select user_id, count(*) as total from "orders" group by "user_id" '
            .'having "user_id" > ? order by "user_id" desc limit 10 offset 5',
            $this->sql($builder),
        );
    }

    public function test_having_between_and_raw(): void
    {
        $builder = $this->builder()
            ->from('orders')
            ->groupBy('user_id')
            ->havingBetween('total', [1, 5])
            ->orHavingRaw('count(*) > ?', [10]);

        $this->assertStringContainsString(
            'having "total" between ? and ? or count(*) > ?',
            $this->sql($builder),
        );
        $this->assertSame([1, 5, 10], $builder->getBindings());
    }

    public function test_in_random_order_drivers(): void
    {
        $this->assertStringContainsString(
            'order by RAND()',
            $this->sql($this->builder('mysql')->from('users')->inRandomOrder()),
        );
        $this->assertStringContainsString(
            'order by RANDOM()',
            $this->sql($this->builder('sqlite')->from('users')->inRandomOrder()),
        );
    }

    public function test_select_sub_and_from_sub(): void
    {
        $selectSub = $this->builder()->from('users')->select('users.id')->selectSub(
            fn (Builder $query) => $query->from('posts')->selectRaw('count(*)')->where('posts.title', 'x'),
            'post_count',
        );

        $this->assertStringContainsString(
            'select "users"."id", (select count(*) from "posts" where "posts"."title" = ?) as "post_count" from "users"',
            $this->sql($selectSub),
        );
        $this->assertSame(['x'], $selectSub->getBindings());

        $fromSub = $this->builder()->fromSub(
            fn (Builder $query) => $query->from('users')->where('id', 9),
            'u',
        )->select('u.id');

        $this->assertStringContainsString('from (select * from "users" where "id" = ?) as "u"', $this->sql($fromSub));
        $this->assertSame([9], $fromSub->getBindings());
    }

    public function test_union_and_union_all(): void
    {
        $union = $this->builder()->from('users')->select('id')
            ->union($this->builder()->from('roles')->select('id'));
        $this->assertSame(
            'select "id" from "users" union select "id" from "roles"',
            $this->sql($union),
        );

        $unionAll = $this->builder()->from('users')->select('id')
            ->unionAll($this->builder()->from('roles')->select('id'));
        $this->assertSame(
            'select "id" from "users" union all select "id" from "roles"',
            $this->sql($unionAll),
        );
    }

    public function test_lock_clauses(): void
    {
        $this->assertStringContainsString(
            'for update',
            $this->sql($this->builder()->from('users')->lockForUpdate()),
        );
        $this->assertStringContainsString(
            'for share',
            $this->sql($this->builder()->from('users')->sharedLock()),
        );
        $this->assertStringContainsString(
            'for update skip locked',
            $this->sql($this->builder()->from('users')->lock('for update skip locked')),
        );
    }

    public function test_bindings_order_across_clauses(): void
    {
        $builder = $this->builder()
            ->fromSub(fn (Builder $query) => $query->from('users')->where('id', 9), 'u')
            ->selectRaw('? as label', ['s'])
            ->joinWhere('posts', 'posts.user_id', '=', 5)
            ->where('a', 2)
            ->groupByRaw('?', ['g'])
            ->havingRaw('?', ['h'])
            ->orderByRaw('?', ['o'])
            ->union($this->builder()->from('roles')->where('b', 3));

        $this->assertSame(['s', 9, 5, 2, 'g', 'h', 'o', 3], $builder->getBindings());
    }

    public function test_empty_wheres_compile_to_empty_string(): void
    {
        $grammar = new Grammar();

        $this->assertSame('', $grammar->compileWheres([]));
        $this->assertSame('', $grammar->whereClauses([]));
    }

    public function test_unknown_where_type_throws(): void
    {
        $grammar = new Grammar();

        $this->expectException(\InvalidArgumentException::class);

        $grammar->compileWheres([['type' => 'unknown']]);
    }

    public function test_truncate_per_driver(): void
    {
        $mysql = $this->builder('mysql')->from('users');
        $pgsql = $this->builder('pgsql')->from('users');
        $sqlite = $this->builder()->from('users');

        $this->assertSame(
            'truncate table `users`',
            $mysql->getGrammar()->compileTruncate($mysql),
        );
        $this->assertSame(
            'truncate table "users"',
            $pgsql->getGrammar()->compileTruncate($pgsql),
        );
        $this->assertSame(
            'delete from "users"',
            $sqlite->getGrammar()->compileTruncate($sqlite),
        );
    }

    public function test_expression_holds_raw_value(): void
    {
        $expression = new Expression('now()');

        $this->assertSame('now()', $expression->value);
    }
}
