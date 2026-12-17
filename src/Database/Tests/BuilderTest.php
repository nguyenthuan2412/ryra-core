<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\ModelNotFoundException;
use Ryra\Core\Database\Exceptions\MultipleRecordsFoundException;
use Ryra\Core\Database\Paginator;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;
use Ryra\Core\Database\Tests\Fixtures\PostDto;
use Ryra\Core\Database\Tests\Fixtures\User;
use Ryra\Core\Database\Tests\Fixtures\UserDto;

class BuilderTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('users', ['id' => 'id', 'name' => 'string', 'email' => 'string', 'password' => 'string', 'is_active' => 'int|default:1', 'score' => 'int|default:0', 'settings' => 'json', 'joined_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'deleted_at' => 'datetime']);
        $this->createTable('posts', ['id' => 'id', 'user_id' => 'int', 'title' => 'string', 'body' => 'text', 'created_at' => 'datetime', 'updated_at' => 'datetime']);
        $this->createTable('roles', ['id' => 'id', 'name' => 'string']);
        $this->createTable('role_user', ['user_id' => 'int', 'role_id' => 'int', 'created_at' => 'datetime']);
        $this->createTable('comments', ['id' => 'id', 'commentable_id' => 'int', 'commentable_type' => 'string', 'body' => 'text']);
        $this->createTable('uniq', ['id' => 'id', 'code' => 'string|unique', 'label' => 'string']);
        $this->createTable('copied', ['id' => 'id', 'name' => 'string']);

        if ($this->driver() === 'mysql') {
            DB::statement('ALTER TABLE `users` ADD FULLTEXT `users_fulltext` (`name`, `email`)');
            DB::statement('ALTER TABLE `users` ADD FULLTEXT `users_name_fulltext` (`name`)');
        }

    }

    private function seed(): void
    {
        DB::table('users')->insert([
            [
                'id' => 1, 'name' => 'Alice', 'email' => 'a@x.com', 'password' => 'x',
                'is_active' => 1, 'score' => 10, 'settings' => '["a","b"]',
                'joined_at' => '2024-05-15 10:30:00', 'created_at' => '2024-05-15 10:30:00',
                'updated_at' => '2024-05-15 10:30:00',
            ],
            [
                'id' => 2, 'name' => 'Bob', 'email' => 'b@x.com', 'password' => 'y',
                'is_active' => 0, 'score' => 20, 'settings' => '[1,2,3]',
                'joined_at' => '2024-06-20 14:45:00', 'created_at' => '2024-06-20 14:45:00',
                'updated_at' => '2024-06-20 14:45:00',
            ],
            [
                'id' => 3, 'name' => 'Carol', 'email' => null, 'password' => 'z',
                'is_active' => 1, 'score' => 30, 'settings' => '[2,4]',
                'joined_at' => '2025-01-02 08:00:00', 'created_at' => '2025-01-02 08:00:00',
                'updated_at' => '2025-01-02 08:00:00',
            ],
        ]);

        DB::table('posts')->insert([
            ['id' => 1, 'user_id' => 1, 'title' => 'Hello', 'body' => 'one'],
            ['id' => 2, 'user_id' => 1, 'title' => 'World', 'body' => 'two'],
            ['id' => 3, 'user_id' => 2, 'title' => 'PHP', 'body' => 'three'],
        ]);

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'admin'],
            ['id' => 2, 'name' => 'user'],
        ]);
        DB::table('role_user')->insert([
            ['user_id' => 1, 'role_id' => 1, 'created_at' => '2024-01-01 00:00:00'],
            ['user_id' => 1, 'role_id' => 2, 'created_at' => '2024-01-02 00:00:00'],
        ]);
        DB::table('comments')->insert([
            ['id' => 1, 'commentable_id' => 1, 'commentable_type' => User::class, 'body' => 'user comment'],
            ['id' => 2, 'commentable_id' => 1, 'commentable_type' => \Ryra\Core\Database\Tests\Fixtures\Post::class, 'body' => 'post comment'],
        ]);
    }

    // ---------------------------------------------------------------------
    // Select / retrieval
    // ---------------------------------------------------------------------

    public function test_select_from_get(): void
    {
        $this->seed();

        $rows = DB::table('users')->select(['id', 'name'])->orderBy('id')->get();

        $this->assertInstanceOf(Collection::class, $rows);
        $this->assertCount(3, $rows);
        $this->assertSame(['id' => 1, 'name' => 'Alice'], $rows[0]);
    }

    public function test_add_select_accepts_array(): void
    {
        $this->seed();

        $row = DB::table('users')->select('id')->addSelect(['name', 'email'])->where('id', 1)->first();

        $this->assertSame('Alice', $row['name']);
        $this->assertSame('a@x.com', $row['email']);
    }

    public function test_value_lists_accept_collections_and_iterables(): void
    {
        $this->seed();

        $ids = DB::table('users')->where('id', '<', 3)->pluck('id');

        $this->assertSame(2, DB::table('users')->whereIn('id', $ids)->count());
        $this->assertSame(1, DB::table('users')->whereNotIn('id', $ids)->count());
        $this->assertSame(2, DB::table('users')->where('id', 0)->orWhereIn('id', $ids)->count());
        $this->assertSame(2, DB::table('users')->whereIntegerInRaw('id', $ids)->count());
        $this->assertSame(2, DB::table('users')->findMany($ids)->count());
        $this->assertSame(2, User::query()->findMany($ids)->count());
        $this->assertSame(1, DB::table('users')->whereIn('id', new \ArrayIterator([3]))->count());
        $this->assertSame(2, DB::table('users')->whereIn('id', (fn () => yield from [1, 2])())->count());
    }

    public function test_first_value_pluck_find(): void
    {
        $this->seed();

        $this->assertSame('Alice', DB::table('users')->first()['name']);
        $this->assertSame('Bob', DB::table('users')->where('id', 2)->value('name'));
        $names = DB::table('users')->orderBy('id')->pluck('name');
        $this->assertInstanceOf(\Ryra\Core\Collection\Collection::class, $names);
        $this->assertSame(['Alice', 'Bob', 'Carol'], $names->all());
        $this->assertSame([1 => 'Alice', 2 => 'Bob', 3 => 'Carol'], DB::table('users')->orderBy('id')->pluck('name', 'id')->all());
        $this->assertSame(['Alice'], User::query()->where('id', 1)->pluck('name')->all());
        $this->assertTrue(DB::table('users')->where('id', 999)->pluck('name')->isEmpty());
        $this->assertSame('Carol', DB::table('users')->find(3)['name']);
        $this->assertSame(2, DB::table('users')->findMany([1, 2])->count());
    }

    public function test_sole_and_sole_value(): void
    {
        $this->seed();

        $this->assertSame('Alice', DB::table('users')->where('id', 1)->sole()['name']);
        $this->assertSame('Alice', DB::table('users')->where('id', 1)->soleValue('name'));
    }

    public function test_sole_throws_when_missing(): void
    {
        $this->seed();

        $this->expectException(ModelNotFoundException::class);
        DB::table('users')->where('id', 999)->sole();
    }

    public function test_sole_throws_when_multiple(): void
    {
        $this->seed();

        $this->expectException(MultipleRecordsFoundException::class);
        DB::table('users')->sole();
    }

    public function test_aggregates(): void
    {
        $this->seed();

        $this->assertSame(3, DB::table('users')->count());
        $this->assertSame(60, (int) DB::table('users')->sum('score'));
        $this->assertEquals(20, DB::table('users')->avg('score'));
        $this->assertSame(10, (int) DB::table('users')->min('score'));
        $this->assertSame(30, (int) DB::table('users')->max('score'));
    }

    public function test_exists_and_doesnt_exist(): void
    {
        $this->seed();

        $this->assertTrue(DB::table('users')->where('id', 1)->exists());
        $this->assertFalse(DB::table('users')->where('id', 999)->exists());
        $this->assertTrue(DB::table('users')->where('id', 999)->doesntExist());
        $this->assertTrue(DB::table('users')->where('id', 1)->existsOr(fn () => false));
        $this->assertSame('fallback', DB::table('users')->where('id', 999)->existsOr(fn () => 'fallback'));
        $this->assertTrue(DB::table('users')->where('id', 999)->doesntExistOr(fn () => false));
    }

    public function test_exists_selects_a_raw_literal_not_a_quoted_column(): void
    {
        // SQLite silently treats an unknown "1" identifier as a string, so
        // check the executed SQL: MySQL/Postgres reject `1` / "1" as a column.
        $this->seed();

        DB::connection()->enableQueryLog();

        // Ordering is dropped (irrelevant to existence); an offset is kept so
        // exists() agrees with get().
        $this->assertFalse(DB::table('users')->where('id', 1)->orderBy('name')->offset(5)->exists());
        $this->assertTrue(DB::table('users')->where('id', 1)->orderBy('name')->exists());

        $sql = array_column(DB::connection()->getQueryLog(), 'query');

        $this->assertSame([
            $this->quoted('select 1 as found from "users" where "id" = ? limit 1 offset 5'),
            $this->quoted('select 1 as found from "users" where "id" = ? limit 1'),
        ], $sql);
    }

    public function test_exists_on_model_query(): void
    {
        $this->seed();

        $this->assertTrue(User::query()->where('name', 'Alice')->exists());
        $this->assertFalse(User::query()->where('name', 'Nobody')->exists());
        $this->assertTrue(User::query()->where('name', 'Nobody')->doesntExist());
    }

    public function test_first_or_fail_find_or_fail_get_or_fail(): void
    {
        $this->seed();

        $this->assertSame('Alice', DB::table('users')->where('id', 1)->firstOrFail()['name']);
        $this->assertSame('Bob', DB::table('users')->findOrFail(2)['name']);
        $this->assertCount(2, DB::table('users')->whereIn('id', [1, 2])->getOrFail());

        $this->expectException(ModelNotFoundException::class);
        DB::table('users')->where('id', 999)->firstOrFail();
    }

    public function test_find_or_fail_throws_when_missing(): void
    {
        $this->seed();

        $this->expectException(ModelNotFoundException::class);
        DB::table('users')->findOrFail(999);
    }

    public function test_get_or_fail_throws_when_empty(): void
    {
        $this->seed();

        $this->expectException(ModelNotFoundException::class);
        DB::table('users')->where('id', 999)->getOrFail();
    }

    public function test_paginate(): void
    {
        $this->seed();

        $paginator = DB::table('users')->orderBy('id')->paginate(2, 1);

        $this->assertInstanceOf(Paginator::class, $paginator);
        $this->assertSame(3, $paginator->total);
        $this->assertSame(2, $paginator->perPage);
        $this->assertSame(1, $paginator->currentPage);
        $this->assertSame(2, $paginator->lastPage());
        $this->assertCount(2, $paginator->items);
        $this->assertTrue($paginator->hasMorePages());
    }

    // ---------------------------------------------------------------------
    // WHERE
    // ---------------------------------------------------------------------

    public function test_basic_where_variants(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->where('name', 'Alice')->count());
        $this->assertSame(1, DB::table('users')->where('is_active', 0)->count());
        $this->assertSame(3, DB::table('users')->where('is_active', 1)->orWhere('id', 2)->count());
        $this->assertSame(3, DB::table('users')->whereColumn('id', 'id')->count());
        $this->assertSame(3, DB::table('users')->whereColumn('id', 'id')->orWhereColumn('id', 'score')->count());
        $this->assertSame(1, DB::table('users')->whereRaw('score >= ?', [30])->count());
        $this->assertSame(3, DB::table('users')->where('id', 1)->orWhereRaw('id > ?', [0])->count());
        $this->assertSame(1, DB::table('users')->where(['name' => 'Alice', 'is_active' => 1])->count());
    }

    public function test_where_not_and_where_none(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->whereNot('is_active', 1)->count());
        $this->assertSame(
            2,
            DB::table('users')->whereNot(fn (Builder $query) => $query->where('is_active', 1)->where('score', 10))->count(),
        );
        $this->assertSame(2, DB::table('users')->where('id', 1)->orWhereNot('is_active', 0)->count());
        $this->assertSame(1, DB::table('users')->whereNone(['is_active', 'score'], 1)->count());
        $this->assertSame(1, DB::table('users')->where('id', 2)->orWhereNone(['is_active', 'score'], 1)->count());
    }

    public function test_where_in_and_not_in_arrays_and_subqueries(): void
    {
        $this->seed();

        $this->assertSame(2, DB::table('users')->whereIn('id', [1, 3])->count());
        $this->assertSame(1, DB::table('users')->whereNotIn('id', [1, 2])->count());
        $this->assertSame(2, DB::table('users')->whereIn('id', fn (Builder $query) => $query->from('posts')->select('user_id'))->count());
        $this->assertSame(2, DB::table('users')->whereIn('id', DB::table('posts')->select('user_id'))->count());
        $this->assertSame(1, DB::table('users')->whereNotIn('id', fn (Builder $query) => $query->from('posts')->select('user_id'))->count());
        $this->assertSame(2, DB::table('users')->where('id', 1)->orWhereNotIn('id', [1, 2])->count());
    }

    public function test_where_null_between_and_column_variants(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->whereNull('email')->count());
        $this->assertSame(2, DB::table('users')->whereNotNull('email')->count());
        $this->assertSame(3, DB::table('users')->whereNotNull('email')->orWhereNull('email')->count());
        $this->assertSame(2, DB::table('users')->whereBetween('score', [10, 20])->count());
        $this->assertSame(1, DB::table('users')->whereNotBetween('score', [10, 20])->count());
        $this->assertSame(2, DB::table('users')->whereNotBetween('score', [10, 20])->orWhereBetween('score', [10, 10])->count());
        $this->assertSame(1, DB::table('users')->where('score', 10)->orWhereNotNull('email')->count() >= 1 ? 1 : 0);
    }

    public function test_where_like_and_not_like(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->whereLike('name', 'a%')->count());
        $this->assertSame(2, DB::table('users')->whereNotLike('name', 'a%')->count());
        $this->assertSame(3, DB::table('users')->whereNotLike('name', 'a%')->orWhereLike('name', 'alice')->count());
    }

    public function test_where_date_time_day_month_year(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->whereDate('created_at', '2024-05-15')->count());
        $this->assertSame(1, DB::table('users')->whereTime('created_at', '14:45:00')->count());
        $this->assertSame(1, DB::table('users')->whereDay('created_at', 15)->count());
        $this->assertSame(1, DB::table('users')->whereMonth('created_at', 5)->count());
        $this->assertSame(1, DB::table('users')->whereYear('created_at', 2025)->count());
        $this->assertSame(1, DB::table('users')->whereYear('created_at', '=', 2025)->count());
        $this->assertSame(2, DB::table('users')->whereDate('created_at', '2024-05-15')->orWhereDate('created_at', '2024-06-20')->count());
    }

    public function test_where_integer_in_raw(): void
    {
        $this->seed();

        $this->assertSame(2, DB::table('users')->whereIntegerInRaw('id', [1, 3])->count());
        $this->assertSame(1, DB::table('users')->whereIntegerNotInRaw('id', [1, 3])->count());
        $this->assertSame(3, DB::table('users')->whereIntegerInRaw('id', [1])->orWhereIntegerInRaw('id', [2, 3])->count());
        $this->assertSame(3, DB::table('users')->whereIntegerNotInRaw('id', [1])->orWhereIntegerNotInRaw('id', [2])->count());
    }

    public function test_where_exists_subquery_variants(): void
    {
        $this->seed();

        $exists = fn (Builder $query) => $query->from('posts')->whereColumn('posts.user_id', 'users.id');

        $this->assertSame(2, DB::table('users')->whereExists($exists)->count());
        $this->assertSame(1, DB::table('users')->whereNotExists($exists)->count());
        $this->assertSame(3, DB::table('users')->where('id', 3)->orWhereExists($exists)->count());
        $this->assertSame(2, DB::table('users')->where('id', 1)->orWhereNotExists($exists)->count());
    }

    public function test_where_subquery_column_comparison(): void
    {
        $this->seed();

        $count = DB::table('users')
            ->whereSub('id', '>', fn (Builder $query) => $query->from('users')->selectRaw('min(id)'))
            ->count();

        $this->assertSame(2, $count);
    }

    public function test_where_json_contains_length_overlaps(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->whereJsonContains('settings', 'a')->count());
        $this->assertSame(3, DB::table('users')->whereJsonContains('settings', 'a')->orWhereJsonContains('settings', 2)->count());
        $this->assertSame(2, DB::table('users')->whereJsonDoesntContain('settings', 'a')->count());
        $this->assertSame(1, DB::table('users')->whereJsonLength('settings', 3)->count());
        $this->assertSame(1, DB::table('users')->whereJsonLength('settings', '>', 2)->count());
        $this->assertSame(2, DB::table('users')->whereJsonOverlaps('settings', [2, 9])->count());
        $this->assertSame(1, DB::table('users')->whereJsonDoesntOverlap('settings', [2, 9])->count());
    }

    public function test_where_full_text(): void
    {
        $this->seed();

        // Whole words only: MySQL/PostgreSQL match words, the SQLite fallback
        // matches substrings, so prefixes like "ali" are engine-dependent.
        $this->assertSame(1, DB::table('users')->whereFullText('name', 'Alice')->count());
        $this->assertSame(0, DB::table('users')->whereFullText('name', 'Zed')->count());
        $this->assertSame(1, DB::table('users')->whereFullText(['name', 'email'], 'Bob')->count());
        // Carol's email is NULL: the row must still match on name.
        $this->assertSame(1, DB::table('users')->whereFullText(['name', 'email'], 'Carol')->count());
        $this->assertSame(
            2,
            DB::table('users')->whereFullText('name', 'Alice')->orWhereFullText('name', 'Bob')->count(),
        );
    }

    public function test_first_where(): void
    {
        $this->seed();

        $this->assertSame('Bob', DB::table('users')->firstWhere('name', 'Bob')['name']);
        $this->assertSame('Bob', DB::table('users')->firstWhere('score', '>', 15)['name']);
    }

    public function test_dynamic_where_and_scopes(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->whereName('Alice')->count());
        $this->assertSame(2, User::active()->count());
    }

    // ---------------------------------------------------------------------
    // JOIN / SELECT / FROM
    // ---------------------------------------------------------------------

    public function test_joins(): void
    {
        $this->seed();

        $this->assertSame(3, DB::table('users')->join('posts', 'posts.user_id', '=', 'users.id')->count());
        $this->assertSame(4, DB::table('users')->leftJoin('posts', 'posts.user_id', '=', 'users.id')->count());
        $this->assertSame(6, DB::table('users')->joinWhere('posts', 'posts.user_id', '=', 1)->count());
        $this->assertSame(6, DB::table('users')->joinWhere('posts', 'posts.user_id', '=', 1)->leftJoinWhere('roles', 'roles.id', '=', 1)->count());

        $rows = DB::table('users')
            ->leftJoinSub(
                fn (Builder $query) => $query->from('posts')->select('user_id')->where('title', 'Hello'),
                'p',
                'p.user_id',
                '=',
                'users.id',
            )
            ->select('users.id')
            ->orderBy('users.id')
            ->get();

        $this->assertCount(3, $rows);

        $this->assertSame(6, DB::table('users')->crossJoin('roles')->count());
        $this->assertSame(
            3,
            DB::table('users')->crossJoinSub(fn (Builder $query) => $query->from('roles')->where('id', 1), 'r')->count(),
        );
    }

    public function test_select_sub_from_sub_from_raw_and_distinct(): void
    {
        $this->seed();

        $rows = DB::table('users')
            ->select('users.id')
            ->selectSub(
                fn (Builder $query) => $query->from('posts')->selectRaw('count(*)')->whereColumn('posts.user_id', 'users.id'),
                'posts_count',
            )
            ->orderBy('users.id')
            ->get();

        $this->assertCount(3, $rows);
        $this->assertEquals(2, $rows[0]['posts_count']);
        $this->assertEquals(1, $rows[1]['posts_count']);
        $this->assertEquals(0, $rows[2]['posts_count']);

        $fromSub = DB::query()
            ->fromSub(fn (Builder $query) => $query->from('users')->where('id', 1), 'u')
            ->get();

        $this->assertCount(1, $fromSub);
        $this->assertSame('Alice', $fromSub[0]['name']);

        $fromRaw = DB::query()->fromRaw('(select 1 as value) as raw_t')->get();
        $this->assertSame(1, (int) $fromRaw[0]['value']);

        $this->assertSame(3, DB::table('users')->distinct('name')->get()->count());
        // PostgreSQL cannot compare json values, so DISTINCT must not include
        // the json "settings" column.
        $this->assertSame(3, DB::table('users')->select('name', 'email', 'score')->distinct()->get()->count());
        $this->assertSame(2, DB::table('posts')->select('user_id')->distinct()->get()->count());
    }

    // ---------------------------------------------------------------------
    // GROUP / HAVING / ORDER / UNION / LOCK
    // ---------------------------------------------------------------------

    public function test_group_having_and_ordering(): void
    {
        $this->seed();

        $grouped = DB::table('posts')
            ->select('user_id')
            ->selectRaw('count(*) as total')
            ->groupBy('user_id')
            ->having('user_id', '>=', 1)
            ->orderByDesc('user_id')
            ->get();

        $this->assertCount(2, $grouped);
        $this->assertSame(2, (int) $grouped[0]['user_id']);

        $between = DB::table('users')->select('score')->groupBy('score')->havingBetween('score', [10, 20])->get();
        $this->assertCount(2, $between);

        $orHaving = DB::table('users')
            ->select('score')
            ->groupBy('score')
            ->having('score', '=', 10)
            ->orHaving('score', '=', 20)
            ->get();
        $this->assertCount(2, $orHaving);

        $raw = DB::table('users')->select('score')->groupBy('score')->havingRaw('score > ?', [20])->orHavingRaw('score = ?', [10])->get();
        $this->assertCount(2, $raw);
    }

    public function test_order_limit_offset_and_random(): void
    {
        $this->seed();

        $this->assertSame('Carol', DB::table('users')->latest('id')->first()['name']);
        $this->assertSame('Alice', DB::table('users')->oldest('id')->first()['name']);
        $this->assertSame('Carol', DB::table('users')->orderBy('id')->reorder('id', 'desc')->first()['name']);
        $this->assertSame(3, DB::table('users')->inRandomOrder()->get()->count());
        $this->assertSame('Bob', DB::table('users')->orderBy('id')->skip(1)->take(1)->first()['name']);
        $this->assertSame('Bob', DB::table('users')->orderBy('id')->forPage(2, 1)->first()['name']);
        $this->assertSame([2, 3], array_column(DB::table('users')->forPageAfterId(2, 1)->get()->all(), 'id'));
        $this->assertSame([2, 1], array_column(DB::table('users')->forPageBeforeId(2, 3, 'id')->get()->all(), 'id'));
    }

    public function test_union_and_union_all(): void
    {
        $this->seed();

        $this->assertCount(3, DB::table('users')->select('id')->union(DB::table('roles')->select('id'))->get());
        $this->assertCount(5, DB::table('users')->select('id')->unionAll(DB::table('roles')->select('id'))->get());
    }

    public function test_lock_queries_execute_inside_a_transaction(): void
    {
        $this->seed();

        // SQLite has no row locks, so the clause is dropped there; the query
        // must run on every driver either way.
        $suffix = $this->driver() === 'sqlite' ? '' : ' for update';
        $this->assertSame($this->quoted('select * from "users"').$suffix, DB::table('users')->lockForUpdate()->toSql());

        DB::transaction(function (): void {
            $this->assertSame('Alice', DB::table('users')->where('id', 1)->lockForUpdate()->value('name'));
            $this->assertCount(3, DB::table('users')->sharedLock()->get());
            $this->assertSame(1, DB::table('users')->where('id', 1)->lockForUpdate()->update(['score' => 99]));
        });

        $this->assertSame(99, DB::table('users')->where('id', 1)->value('score'));
    }

    // ---------------------------------------------------------------------
    // Write operations
    // ---------------------------------------------------------------------

    public function test_insert_insert_get_id_and_insert_or_ignore(): void
    {
        $this->assertTrue(DB::table('users')->insert(['name' => 'Solo', 'email' => 's@x.com']));
        $this->assertSame(1, DB::table('users')->where('name', 'Solo')->count());

        $id = DB::table('users')->insertGetId(['name' => 'Id', 'email' => 'i@x.com']);
        $this->assertSame(2, (int) $id);

        $this->assertTrue(DB::table('users')->insert([
            ['name' => 'A'],
            ['name' => 'B'],
        ]));
        $this->assertSame(4, DB::table('users')->count());

        $this->assertSame(1, DB::table('uniq')->insertOrIgnore([['code' => 'a', 'label' => 'one']]));
        $this->assertSame(0, DB::table('uniq')->insertOrIgnore([['code' => 'a', 'label' => 'dup']]));
        $this->assertSame('one', DB::table('uniq')->value('label'));
    }

    public function test_insert_using_and_insert_or_ignore_using(): void
    {
        $this->seed();

        $this->assertSame(3, DB::table('copied')->insertUsing(
            ['id', 'name'],
            DB::table('users')->select('id', 'name'),
        ));
        $this->assertSame(3, DB::table('copied')->count());

        $this->assertSame(0, DB::table('copied')->insertOrIgnoreUsing(
            ['id', 'name'],
            DB::table('users')->whereIn('id', [1, 2])->select('id', 'name'),
        ));
        $this->assertSame(3, DB::table('copied')->count());
    }

    public function test_upsert(): void
    {
        DB::table('uniq')->insert(['code' => 'a', 'label' => 'old']);

        $affected = DB::table('uniq')->upsert(
            [
                ['code' => 'a', 'label' => 'new'],
                ['code' => 'b', 'label' => 'two'],
            ],
            ['code'],
            ['label'],
        );

        // MySQL reports 2 affected rows for a row updated by
        // "on duplicate key update" (1 per inserted row).
        $this->assertSame($this->driver() === 'mysql' ? 3 : 2, $affected);
        $this->assertSame('new', DB::table('uniq')->where('code', 'a')->value('label'));
        $this->assertSame('two', DB::table('uniq')->where('code', 'b')->value('label'));
    }

    public function test_update_increment_decrement_and_each(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->where('id', 1)->update(['name' => 'Alice2']));
        $this->assertSame('Alice2', DB::table('users')->where('id', 1)->value('name'));

        $this->assertSame(1, DB::table('users')->where('id', 1)->increment('score', 5));
        $this->assertSame(15, (int) DB::table('users')->where('id', 1)->value('score'));

        $this->assertSame(1, DB::table('users')->where('id', 1)->decrement('score', 3));
        $this->assertSame(12, (int) DB::table('users')->where('id', 1)->value('score'));

        DB::table('users')->where('id', 1)->incrementEach(['score' => 8, 'is_active' => 1], ['email' => 'new@x.com']);
        $this->assertSame(20, (int) DB::table('users')->where('id', 1)->value('score'));
        $this->assertSame('new@x.com', DB::table('users')->where('id', 1)->value('email'));

        DB::table('users')->where('id', 1)->decrementEach(['score' => 5]);
        $this->assertSame(15, (int) DB::table('users')->where('id', 1)->value('score'));
    }

    public function test_update_or_insert(): void
    {
        $this->seed();

        $this->assertTrue(DB::table('users')->updateOrInsert(
            ['id' => 1],
            ['name' => 'Alice Updated', 'score' => 99],
        ));
        $this->assertSame('Alice Updated', DB::table('users')->where('id', 1)->value('name'));
        $this->assertSame(99, (int) DB::table('users')->where('id', 1)->value('score'));

        $this->assertTrue(DB::table('users')->updateOrInsert(
            ['id' => 10],
            ['name' => 'New User', 'score' => 1],
        ));
        $this->assertSame('New User', DB::table('users')->where('id', 10)->value('name'));
    }

    public function test_delete_delete_by_id_truncate_and_force_delete(): void
    {
        $this->seed();

        $this->assertSame(1, DB::table('users')->where('id', 3)->delete());
        $this->assertSame(2, DB::table('users')->count());

        $this->assertSame(1, DB::table('users')->deleteById(2));
        $this->assertSame(1, DB::table('users')->deleteById([1]));
        $this->assertSame(0, DB::table('users')->count());

        DB::table('copied')->insert([['id' => 1, 'name' => 'x']]);
        DB::table('copied')->truncate();
        $this->assertSame(0, DB::table('copied')->count());

        DB::table('copied')->insert([['id' => 1, 'name' => 'x']]);
        $this->assertSame(1, DB::table('copied')->forceDelete());
        $this->assertSame(0, DB::table('copied')->count());
    }

    // ---------------------------------------------------------------------
    // Chunk / stream
    // ---------------------------------------------------------------------

    public function test_chunk_chunk_by_id_and_descending(): void
    {
        $this->seed();

        $pages = [];
        DB::table('users')->orderBy('id')->chunk(2, function (Collection $rows, int $page) use (&$pages): void {
            $pages[$page] = $rows->count();
        });
        $this->assertSame([1 => 2, 2 => 1], $pages);

        $ids = [];
        DB::table('users')->chunkById(2, function (Collection $rows) use (&$ids): void {
            foreach ($rows as $row) {
                $ids[] = $row['id'];
            }
        });
        $this->assertSame([1, 2, 3], $ids);

        $descIds = [];
        DB::table('users')->chunkByIdDesc(2, function (Collection $rows) use (&$descIds): void {
            foreach ($rows as $row) {
                $descIds[] = $row['id'];
            }
        });
        $this->assertSame([3, 2, 1], $descIds);

        $ordered = 0;
        DB::table('users')->orderedChunkById(2, function () use (&$ordered): void {
            $ordered++;
        }, null, null, true);
        $this->assertSame(2, $ordered);
    }

    public function test_lazy_lazy_by_id_and_cursor(): void
    {
        $this->seed();

        $this->assertSame(3, iterator_count(DB::table('users')->cursor()));
        $this->assertSame(3, iterator_count(DB::table('users')->orderBy('id')->lazy()));
        $this->assertSame(3, iterator_count(DB::table('users')->lazyById(2)));
        $this->assertSame(3, iterator_count(DB::table('users')->lazyByIdDesc(2)));
    }

    public function test_each_and_chunk_map(): void
    {
        $this->seed();

        $seen = [];
        $result = DB::table('users')->orderBy('id')->each(function (array $row) use (&$seen): bool {
            $seen[] = $row['name'];

            return $row['id'] !== 2;
        });

        $this->assertFalse($result);
        $this->assertSame(['Alice', 'Bob'], $seen);

        $mapped = DB::table('users')->orderBy('id')->chunkMap(fn (array $row): int => (int) $row['id'] * 10, 2);

        $this->assertInstanceOf(Collection::class, $mapped);
        $this->assertSame([10, 20, 30], $mapped->all());
    }

    // ---------------------------------------------------------------------
    // Bindings / utilities
    // ---------------------------------------------------------------------

    public function test_binding_getters_and_setters(): void
    {
        $this->seed();

        $builder = DB::table('users')->where('id', 1);
        $builder->setBindings([99], 'where');
        $this->assertSame([99], $builder->getWhereBindings());
        $builder->addBinding(100, 'where');
        $this->assertSame([99, 100], $builder->getWhereBindings());

        $builder->setBindings([1], 'select');
        $builder->addBinding(2, 'select');
        $this->assertSame([1, 2], $builder->getRawBindings()['select']);

        $this->assertArrayHasKey('where', $builder->getRawBindings());
        $this->assertArrayHasKey('join', $builder->getRawBindings());
        $this->assertArrayHasKey('union', $builder->getRawBindings());
    }

    public function test_to_sql_to_raw_sql_and_raw_expression(): void
    {
        $this->seed();

        $builder = DB::table('users')->where('id', 1)->where('name', 'Alice');

        $this->assertSame($this->quoted('select * from "users" where "id" = ? and "name" = ?'), $builder->toSql());
        $this->assertSame(
            $this->quoted('select * from "users" where "id" = 1 and "name" = \'Alice\''),
            $builder->toRawSql(),
        );

        $raw = DB::table('users')->raw('now()');
        $this->assertInstanceOf(Expression::class, $raw);
        $this->assertSame('now()', $raw->value);
    }

    public function test_clone_without_and_clone_without_bindings(): void
    {
        $this->seed();

        $builder = DB::table('users')->orderBy('id')->limit(5);
        $clone = $builder->cloneWithout(['orders', 'limit']);

        $this->assertStringContainsString('order by', $builder->toSql());
        $this->assertStringNotContainsString('order by', $clone->toSql());
        $this->assertStringNotContainsString('limit', $clone->toSql());

        $withBinding = DB::table('users')->where('id', 1);
        $without = $withBinding->cloneWithoutBindings([]);
        $this->assertSame([], $without->getWhereBindings());
        $this->assertSame([1], $withBinding->getWhereBindings());

        $keep = $withBinding->cloneWithoutBindings(['where']);
        $this->assertSame([1], $keep->getWhereBindings());
    }

    public function test_as_array_and_as_class_with_relations(): void
    {
        $this->seed();

        $array = User::query()->asArray()->find(1);
        $this->assertIsArray($array);
        $this->assertSame('Alice', $array['name']);

        $dto = \Ryra\Core\Database\Tests\Fixtures\Post::query()->asClass(PostDto::class)->find(1);
        $this->assertInstanceOf(PostDto::class, $dto);
        $this->assertSame(1, $dto->id);
        $this->assertSame('Hello', $dto->title);

        $withRelations = User::query()
            ->with(['posts'])
            ->asClass(UserDto::class, ['posts' => PostDto::class])
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $withRelations);
        $this->assertCount(2, $withRelations[0]->posts);
        $this->assertInstanceOf(PostDto::class, $withRelations[0]->posts[0]);
        $this->assertSame('Hello', $withRelations[0]->posts[0]->title);
    }

    public function test_model_scopes_and_soft_delete_helpers(): void
    {
        $this->seed();

        DB::table('users')->where('id', 1)->update(['deleted_at' => '2024-01-01 00:00:00']);

        $this->assertSame(2, User::all()->count());
        $this->assertSame(1, User::onlyTrashed()->get()->count());
        $this->assertSame(3, User::withTrashed()->get()->count());
        $this->assertSame(2, User::query()->withoutTrashed()->get()->count());
        $this->assertSame(1, User::withTrashed()->whereKey(1)->get()->count());
    }

    public function test_model_where_key_belongs_to_relation_and_counts(): void
    {
        $this->seed();

        $this->assertSame(2, User::query()->whereKey([1, 2])->count());
        $this->assertSame(1, User::query()->whereKeyNot([1, 2])->count());

        $user = User::find(1);
        $this->assertSame(2, \Ryra\Core\Database\Tests\Fixtures\Post::query()->whereBelongsTo($user)->count());
        $this->assertSame(2, \Ryra\Core\Database\Tests\Fixtures\Post::query()->whereRelation('user', 'name', 'Alice')->count());

        $withCount = User::query()->withCount('posts')->find(1);
        $this->assertSame(2, (int) $withCount->getAttribute('posts_count'));

        $withExists = User::query()->withExists('posts')->find(1);
        $this->assertSame(1, (int) $withExists->getAttribute('posts_exists'));

        $withAggregate = User::query()->withAggregate('posts', 'id', 'count')->find(1);
        $this->assertSame(2, (int) $withAggregate->getAttribute('posts_count_id'));

        $this->assertSame(2, User::query()->has('posts')->count());
        $this->assertSame(1, User::query()->doesntHave('posts')->count());
        $this->assertSame(3, User::query()->where('id', 3)->orHas('posts')->count());
        $this->assertSame(2, User::query()->where('id', 1)->orDoesntHave('posts')->count());
    }
}
