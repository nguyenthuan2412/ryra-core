<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use DateTimeImmutable;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\PrimaryKey;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;

/**
 * Executes every statement whose SQL differs between MySQL, PostgreSQL and
 * SQLite against a real server (run with DB_TEST_DRIVER=mysql|pgsql|sqlite).
 *
 * GrammarTest only checks the generated strings; these tests make sure the
 * engine actually accepts them and that results are the same everywhere.
 */
class DriverSyntaxTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('people', [
            'id' => 'id',
            'name' => 'string',
            'email' => 'string|unique',
            'score' => 'int|default:0',
            'ratio' => 'float',
            'price' => 'decimal',
            'active' => 'bool',
            'tags' => 'json',
            'meta' => 'jsonb',
            'born_on' => 'date',
            'wake_at' => 'time',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ]);
        $this->createTable('articles', [
            'id' => 'id',
            'person_id' => 'int',
            'title' => 'string',
            'body' => 'text',
        ]);
        // Identifiers that are reserved words on at least one engine.
        $this->createTable('order', ['id' => 'id', 'group' => 'string', 'key' => 'int', 'user' => 'string']);
        $this->createTable('counters', ['code' => 'string|primary', 'hits' => 'int|default:0', 'label' => 'string']);
        $this->createTable('accounts', ['account_no' => 'id', 'name' => 'string']);

        if ($this->driver() === 'mysql') {
            DB::statement('ALTER TABLE `articles` ADD FULLTEXT `articles_title_body` (`title`, `body`)');
            DB::statement('ALTER TABLE `articles` ADD FULLTEXT `articles_title` (`title`)');
        }

        DB::table('people')->insert([
            [
                'id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com', 'score' => 10, 'ratio' => 0.5,
                'price' => '10.50', 'active' => true, 'tags' => '["php","sql"]',
                'meta' => '{"role":"admin","langs":["vi","en"],"level":{"n":3}}',
                'born_on' => '1990-01-15', 'wake_at' => '06:30:00',
                'created_at' => '2024-05-15 10:30:00', 'updated_at' => '2024-05-15 10:30:00',
            ],
            [
                'id' => 2, 'name' => 'bob', 'email' => 'bob@example.com', 'score' => 20, 'ratio' => 1.25,
                'price' => '20.25', 'active' => false, 'tags' => '["go"]',
                'meta' => '{"role":"user","langs":["en"],"level":{"n":1}}',
                'born_on' => '1985-06-20', 'wake_at' => '07:45:00',
                'created_at' => '2024-06-20 14:45:00', 'updated_at' => '2024-06-20 14:45:00',
            ],
            [
                'id' => 3, 'name' => 'Carol', 'email' => 'carol@example.com', 'score' => 30, 'ratio' => null,
                'price' => '0.00', 'active' => true, 'tags' => '[]',
                'meta' => '{"role":"user","langs":[],"level":{"n":2}}',
                'born_on' => '2000-12-31', 'wake_at' => '23:59:59',
                'created_at' => '2025-01-02 08:00:00', 'updated_at' => '2025-01-02 08:00:00',
            ],
        ]);

        DB::table('articles')->insert([
            ['id' => 1, 'person_id' => 1, 'title' => 'Database drivers', 'body' => 'Postgres and MySQL syntax differ'],
            ['id' => 2, 'person_id' => 1, 'title' => 'Swoole coroutines', 'body' => null],
            ['id' => 3, 'person_id' => 2, 'title' => 'Connection pools', 'body' => 'Coroutines share a database pool'],
        ]);
    }

    // ---------------------------------------------------------------------
    // INSERT variants
    // ---------------------------------------------------------------------

    public function test_insert_get_id_returns_integer_ids_on_every_driver(): void
    {
        $id = DB::table('people')->insertGetId(['name' => 'Dan', 'email' => 'dan@example.com']);

        $this->assertSame(4, $id);
        $this->assertSame('Dan', DB::table('people')->where('id', $id)->value('name'));

        $next = DB::table('people')->insertGetId(['name' => 'Eve', 'email' => 'eve@example.com']);
        $this->assertSame(5, $next);
    }

    public function test_insert_get_id_with_a_custom_primary_key_column(): void
    {
        // Like Laravel, the second argument names the key column (PostgreSQL
        // reads it back with "returning"); MySQL/SQLite use the last insert id.
        $this->assertSame(1, DB::table('accounts')->insertGetId(['name' => 'one'], 'account_no'));
        $this->assertSame(2, DB::table('accounts')->insertGetId(['name' => 'two'], 'account_no'));
        $this->assertSame('two', DB::table('accounts')->where('account_no', 2)->value('name'));
    }

    public function test_model_insert_uses_the_right_sequence_for_a_custom_primary_key(): void
    {
        $first = DriverAccount::create(['name' => 'first']);
        $second = DriverAccount::create(['name' => 'second']);

        $this->assertSame(1, $first->getKey());
        $this->assertSame(2, $second->getKey());
        $this->assertSame('second', DriverAccount::find(2)?->name);
    }

    public function test_model_insert_and_update_with_reserved_word_table_and_columns(): void
    {
        $model = DriverOrder::create(['group' => 'g1', 'key' => 7, 'user' => 'u1']);

        $this->assertSame(1, $model->getKey());

        $model->group = 'g2';
        $model->save();

        $row = DB::table('order')->where('key', 7)->first();
        $this->assertSame('g2', $row['group']);
        $this->assertSame('u1', $row['user']);
        $this->assertSame(1, DB::table('order')->where('group', 'g2')->orderBy('key')->groupBy('group', 'key')->count());
        $this->assertSame(1, DB::table('order')->where('order.group', 'g2')->delete());
    }

    public function test_multi_row_insert_and_null_values(): void
    {
        DB::table('articles')->insert([
            ['person_id' => 3, 'title' => 'a', 'body' => null],
            ['person_id' => 3, 'title' => 'b', 'body' => 'text'],
        ]);

        $this->assertSame(2, DB::table('articles')->where('person_id', 3)->count());
        $this->assertSame(2, DB::table('articles')->whereNull('body')->count());
    }

    public function test_insert_or_ignore_skips_duplicates(): void
    {
        $this->assertSame(0, DB::table('people')->insertOrIgnore(['name' => 'dup', 'email' => 'alice@example.com']));
        $this->assertSame(1, DB::table('people')->insertOrIgnore(['name' => 'new', 'email' => 'new@example.com']));
        $this->assertSame(1, DB::table('people')->insertOrIgnore([
            ['name' => 'dup', 'email' => 'bob@example.com'],
            ['name' => 'fresh', 'email' => 'fresh@example.com'],
        ]));
        $this->assertSame(5, DB::table('people')->count());
        $this->assertSame('Alice', DB::table('people')->where('email', 'alice@example.com')->value('name'));
    }

    public function test_insert_or_ignore_using_a_subquery(): void
    {
        DB::table('counters')->insert(['code' => 'Alice', 'hits' => 1]);

        $inserted = DB::table('counters')->insertOrIgnoreUsing(
            ['code', 'hits'],
            DB::table('people')->select('name', 'score')->whereIn('id', [1, 2]),
        );

        $this->assertSame(1, $inserted);
        $this->assertSame(1, DB::table('counters')->where('code', 'Alice')->value('hits'));
        $this->assertSame(20, DB::table('counters')->where('code', 'bob')->value('hits'));
    }

    public function test_insert_using_a_subquery(): void
    {
        $inserted = DB::table('counters')->insertUsing(
            ['code', 'hits'],
            fn (Builder $query) => $query->from('people')->select('email', 'score')->where('score', '>=', 20),
        );

        $this->assertSame(2, $inserted);
        $this->assertSame(50, DB::table('counters')->sum('hits'));
    }

    // ---------------------------------------------------------------------
    // UPSERT
    // ---------------------------------------------------------------------

    public function test_upsert_inserts_and_updates(): void
    {
        DB::table('counters')->insert(['code' => 'a', 'hits' => 1, 'label' => 'old']);

        DB::table('counters')->upsert(
            [['code' => 'a', 'hits' => 5, 'label' => 'new'], ['code' => 'b', 'hits' => 2, 'label' => 'bee']],
            ['code'],
            ['hits'],
        );

        $rows = DB::table('counters')->orderBy('code')->get()->all();

        $this->assertSame([
            ['code' => 'a', 'hits' => 5, 'label' => 'old'],
            ['code' => 'b', 'hits' => 2, 'label' => 'bee'],
        ], $rows);
    }

    public function test_upsert_defaults_to_updating_every_non_unique_column(): void
    {
        DB::table('counters')->insert(['code' => 'a', 'hits' => 1, 'label' => 'old']);

        DB::table('counters')->upsert(['code' => 'a', 'hits' => 9, 'label' => 'new'], ['code']);

        $this->assertSame(
            ['code' => 'a', 'hits' => 9, 'label' => 'new'],
            DB::table('counters')->where('code', 'a')->first(),
        );
    }

    public function test_upsert_with_no_update_columns_keeps_existing_rows(): void
    {
        DB::table('counters')->insert(['code' => 'a', 'hits' => 1, 'label' => 'old']);

        DB::table('counters')->upsert(
            [['code' => 'a', 'hits' => 7, 'label' => 'x'], ['code' => 'c', 'hits' => 3, 'label' => 'sea']],
            ['code'],
            [],
        );

        $this->assertSame(1, DB::table('counters')->where('code', 'a')->value('hits'));
        $this->assertSame(3, DB::table('counters')->where('code', 'c')->value('hits'));
    }

    public function test_update_or_insert(): void
    {
        DB::table('counters')->updateOrInsert(['code' => 'z'], ['hits' => 1]);
        DB::table('counters')->updateOrInsert(['code' => 'z'], ['hits' => 2]);

        $this->assertSame(1, DB::table('counters')->count());
        $this->assertSame(2, DB::table('counters')->where('code', 'z')->value('hits'));
    }

    // ---------------------------------------------------------------------
    // UPDATE / DELETE / TRUNCATE
    // ---------------------------------------------------------------------

    public function test_increment_decrement_with_int_and_float_amounts(): void
    {
        DB::table('people')->where('id', 1)->increment('score', 5, ['name' => 'Alice+']);
        DB::table('people')->where('id', 1)->decrement('score', 2);
        DB::table('people')->where('id', 1)->increment('ratio', 0.25);
        DB::table('people')->where('id', 2)->incrementEach(['score' => 1, 'ratio' => 1.5]);
        DB::table('people')->where('id', 2)->decrementEach(['score' => 3]);

        $alice = DB::table('people')->where('id', 1)->first();
        $bob = DB::table('people')->where('id', 2)->first();

        $this->assertSame(13, $alice['score']);
        $this->assertSame('Alice+', $alice['name']);
        $this->assertEqualsWithDelta(0.75, (float) $alice['ratio'], 0.0001);
        $this->assertSame(18, $bob['score']);
        $this->assertEqualsWithDelta(2.75, (float) $bob['ratio'], 0.0001);
    }

    public function test_update_and_delete_return_affected_rows(): void
    {
        $this->assertSame(2, DB::table('people')->where('active', true)->update(['score' => 0]));
        $this->assertSame(1, DB::table('people')->where('active', false)->delete());
        $this->assertSame(1, DB::table('people')->delete(1));
        $this->assertSame(['Carol'], DB::table('people')->pluck('name')->all());
    }

    public function test_truncate_removes_rows_and_restarts_ids(): void
    {
        DB::table('articles')->truncate();

        $this->assertSame(0, DB::table('articles')->count());
        $this->assertSame(1, DB::table('articles')->insertGetId(['person_id' => 1, 'title' => 'again']));
    }

    // ---------------------------------------------------------------------
    // Type handling (bindings and fetched values)
    // ---------------------------------------------------------------------

    public function test_boolean_bindings_work_against_boolean_and_integer_columns(): void
    {
        $this->assertSame(2, DB::table('people')->where('active', true)->count());
        $this->assertSame(1, DB::table('people')->where('active', false)->count());
        $this->assertSame(1, DB::table('people')->where('active', 0)->count());

        // A PHP bool compared with / written to an integer column.
        $this->assertSame(1, DB::table('people')->where('score', '>', 25)->update(['score' => true]));
        $this->assertSame(1, DB::table('people')->where('score', true)->count());
        $this->assertSame(1, DB::table('people')->where('id', 3)->value('score'));
    }

    public function test_fetched_values_have_native_types(): void
    {
        $row = DB::table('people')->where('id', 1)->first();

        $this->assertSame(1, $row['id']);
        $this->assertSame(10, $row['score']);
        $this->assertEqualsWithDelta(0.5, (float) $row['ratio'], 0.0001);
        // DECIMAL comes back as a string ("10.50"); SQLite's NUMERIC affinity
        // stores a REAL, so compare the numeric value.
        $this->assertEqualsWithDelta(10.5, (float) $row['price'], 0.0001);
        $this->assertTrue((bool) $row['active']);
        $this->assertSame('1990-01-15', $row['born_on']);
        $this->assertSame('06:30:00', $row['wake_at']);
        $this->assertSame('2024-05-15 10:30:00', $row['created_at']);
        $this->assertNull(DB::table('people')->where('id', 3)->value('ratio'));
    }

    public function test_aggregates_return_php_numbers(): void
    {
        $this->assertSame(3, DB::table('people')->count());
        $this->assertSame(2, DB::table('people')->count('ratio'));
        $this->assertSame(60, DB::table('people')->sum('score'));
        $this->assertSame(0, DB::table('people')->where('id', 999)->sum('score'));
        $this->assertSame(20.0, (float) DB::table('people')->avg('score'));
        $this->assertSame(10, DB::table('people')->min('score'));
        $this->assertSame(30, DB::table('people')->max('score'));
        $this->assertEqualsWithDelta(30.75, (float) DB::table('people')->sum('price'), 0.0001);
        $this->assertNull(DB::table('people')->where('id', 999)->max('score'));
        $this->assertSame('alice@example.com', DB::table('people')->min('email'));
    }

    public function test_unicode_quotes_and_backslashes_round_trip(): void
    {
        $value = "Nguyễn Văn A — O'Brien \\ \"quoted\" 😀";

        $id = DB::table('people')->insertGetId(['name' => $value, 'email' => 'u@example.com']);

        $this->assertSame($value, DB::table('people')->where('id', $id)->value('name'));
        $this->assertSame($id, DB::table('people')->where('name', $value)->value('id'));

        $raw = DB::table('people')->where('name', $value)->toRawSql();
        $this->assertSame($id, DB::selectOne($raw)['id'] ?? null);
    }

    // ---------------------------------------------------------------------
    // LIKE
    // ---------------------------------------------------------------------

    public function test_like_is_case_insensitive_by_default(): void
    {
        $this->assertSame(['Alice'], DB::table('people')->whereLike('name', 'ALI%')->pluck('name')->all());
        $this->assertSame(['bob'], DB::table('people')->whereLike('name', 'B%')->pluck('name')->all());
        $this->assertSame(2, DB::table('people')->whereNotLike('name', 'a%')->count());
        $this->assertSame(2, DB::table('people')->whereLike('name', 'a%')->orWhereLike('name', 'c%')->count());
    }

    public function test_case_sensitive_like(): void
    {
        $this->assertSame(0, DB::table('people')->whereLike('name', 'ali%', true)->count());
        $this->assertSame(1, DB::table('people')->whereLike('name', 'Ali%', true)->count());
        $this->assertSame(0, DB::table('people')->whereLike('name', 'B%', true)->count());
        $this->assertSame(1, DB::table('people')->whereLike('name', 'b_b', true)->count());
        $this->assertSame(2, DB::table('people')->whereNotLike('name', 'b%', true)->count());
    }

    // ---------------------------------------------------------------------
    // Date / time functions
    // ---------------------------------------------------------------------

    public function test_date_where_clauses_on_datetime_columns(): void
    {
        $this->assertSame(1, DB::table('people')->whereDate('created_at', '2024-05-15')->count());
        $this->assertSame(2, DB::table('people')->whereDate('created_at', '<', '2025-01-01')->count());
        $this->assertSame(1, DB::table('people')->whereDate('created_at', new DateTimeImmutable('2025-01-02 23:00:00'))->count());
        $this->assertSame(1, DB::table('people')->whereTime('created_at', '14:45:00')->count());
        $this->assertSame(2, DB::table('people')->whereTime('created_at', '>=', '10:00:00')->count());
        $this->assertSame(1, DB::table('people')->whereDay('created_at', 15)->count());
        $this->assertSame(1, DB::table('people')->whereDay('created_at', '2')->count());
        $this->assertSame(1, DB::table('people')->whereMonth('created_at', 6)->count());
        $this->assertSame(2, DB::table('people')->whereYear('created_at', 2024)->count());
        $this->assertSame(1, DB::table('people')->whereYear('created_at', '>', 2024)->count());
        $this->assertSame(
            2,
            DB::table('people')->whereDate('created_at', '2024-05-15')->orWhereDate('created_at', '2025-01-02')->count(),
        );
    }

    public function test_date_where_clauses_on_date_and_time_columns(): void
    {
        $this->assertSame(1, DB::table('people')->whereDate('born_on', '1990-01-15')->count());
        $this->assertSame(1, DB::table('people')->whereYear('born_on', 2000)->count());
        $this->assertSame(1, DB::table('people')->whereMonth('born_on', 12)->count());
        $this->assertSame(1, DB::table('people')->whereTime('wake_at', '07:45:00')->count());
        $this->assertSame(['Carol'], DB::table('people')->whereTime('wake_at', '>', '12:00:00')->pluck('name')->all());
    }

    public function test_between_on_datetime_columns(): void
    {
        $this->assertSame(
            2,
            DB::table('people')->whereBetween('created_at', ['2024-01-01 00:00:00', '2024-12-31 23:59:59'])->count(),
        );
    }

    // ---------------------------------------------------------------------
    // JSON
    // ---------------------------------------------------------------------

    public function test_json_contains_on_json_column(): void
    {
        $this->assertSame(1, DB::table('people')->whereJsonContains('tags', 'php')->count());
        $this->assertSame(1, DB::table('people')->whereJsonContains('tags', ['php', 'sql'])->count());
        // Every listed value must be present, not just one of them.
        $this->assertSame(0, DB::table('people')->whereJsonContains('tags', ['php', 'rust'])->count());
        $this->assertSame(2, DB::table('people')->whereJsonDoesntContain('tags', 'php')->count());
        $this->assertSame(
            2,
            DB::table('people')->whereJsonContains('tags', 'php')->orWhereJsonContains('tags', 'go')->count(),
        );
    }

    public function test_json_contains_with_path_on_jsonb_column(): void
    {
        $this->assertSame(2, DB::table('people')->whereJsonContains('meta', 'en', path: 'langs')->count());
        $this->assertSame(1, DB::table('people')->whereJsonContains('meta', 'vi', path: 'langs')->count());
        $this->assertSame(1, DB::table('people')->whereJsonContains('meta', ['vi', 'en'], path: 'langs')->count());
        $this->assertSame(0, DB::table('people')->whereJsonContains('meta', 'fr', path: 'langs')->count());
        $this->assertSame(1, DB::table('people')->whereJsonContains('meta', 3, path: 'level.n')->count());
    }

    public function test_json_length(): void
    {
        $this->assertSame(1, DB::table('people')->whereJsonLength('tags', 2)->count());
        $this->assertSame(1, DB::table('people')->whereJsonLength('tags', 0)->count());
        $this->assertSame(2, DB::table('people')->whereJsonLength('tags', '>', 0)->count());
        $this->assertSame(1, DB::table('people')->whereJsonLength('meta', 2, path: 'langs')->count());
        $this->assertSame(2, DB::table('people')->whereJsonLength('meta', '>=', 1, path: 'langs')->count());
    }

    public function test_json_overlaps(): void
    {
        $this->assertSame(2, DB::table('people')->whereJsonOverlaps('tags', ['sql', 'go', 'rust'])->count());
        $this->assertSame(0, DB::table('people')->whereJsonOverlaps('tags', ['rust'])->count());
        $this->assertSame(1, DB::table('people')->whereJsonDoesntOverlap('tags', ['php', 'go'])->count());
    }

    // ---------------------------------------------------------------------
    // Full text
    // ---------------------------------------------------------------------

    public function test_full_text_single_and_multiple_columns(): void
    {
        $this->assertSame([1], DB::table('articles')->whereFullText('title', 'drivers')->pluck('id')->all());
        $this->assertSame(
            [1, 3],
            DB::table('articles')->whereFullText(['title', 'body'], 'database')->orderBy('id')->pluck('id')->all(),
        );
        // Article 2 has a NULL body: it must still match on its title.
        $this->assertSame(
            [2],
            DB::table('articles')->whereFullText(['title', 'body'], 'swoole')->pluck('id')->all(),
        );
        $this->assertSame(0, DB::table('articles')->whereFullText('title', 'nothing')->count());
    }

    // ---------------------------------------------------------------------
    // SELECT features with per-driver syntax
    // ---------------------------------------------------------------------

    public function test_in_random_order_runs(): void
    {
        $names = DB::table('people')->inRandomOrder()->pluck('name')->sort()->values()->all();

        $this->assertSame(['Alice', 'Carol', 'bob'], $names);
        $this->assertNotNull(DB::table('people')->inRandomOrder()->first());
    }

    public function test_union_of_ordered_and_limited_queries(): void
    {
        $first = DB::table('people')->select('name')->orderBy('score')->limit(1);
        $last = DB::table('people')->select('name')->orderByDesc('score')->limit(1);

        $names = $first->union($last)->get()->pluck('name')->sort()->values()->all();

        $this->assertSame(['Alice', 'Carol'], $names);
    }

    public function test_union_all_keeps_duplicates(): void
    {
        $rows = DB::table('people')->select('name')->where('id', 1)
            ->unionAll(DB::table('people')->select('name')->where('id', 1))
            ->get();

        $this->assertCount(2, $rows);
    }

    public function test_group_by_having_with_aggregate_expression(): void
    {
        $rows = DB::table('articles')
            ->select('person_id')
            ->selectRaw('count(*) as total')
            ->groupBy('person_id')
            ->havingRaw('count(*) > ?', [1])
            ->get()
            ->all();

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['person_id']);
        $this->assertSame(2, (int) $rows[0]['total']);
    }

    public function test_join_with_aliases_and_qualified_columns(): void
    {
        $rows = DB::table('people as p')
            ->join('articles as a', 'a.person_id', '=', 'p.id')
            ->select('p.name', 'a.title')
            ->where('p.id', 1)
            ->orderBy('a.id')
            ->get()
            ->all();

        $this->assertSame([
            ['name' => 'Alice', 'title' => 'Database drivers'],
            ['name' => 'Alice', 'title' => 'Swoole coroutines'],
        ], $rows);

        $this->assertSame(
            3,
            DB::table('people')->leftJoin('articles', 'articles.person_id', '=', 'people.id')->whereNull('articles.id')->value('people.id'),
        );
    }

    public function test_limit_offset_pagination(): void
    {
        $this->assertSame(['bob'], DB::table('people')->orderBy('id')->offset(1)->limit(1)->pluck('name')->all());
        $this->assertSame(['Carol'], DB::table('people')->orderBy('id')->forPage(3, 1)->pluck('name')->all());

        $page = DB::table('people')->orderBy('id')->paginate(2, 2);
        $this->assertSame(3, $page->total);
        $this->assertSame(1, $page->count());
        $this->assertSame(2, $page->lastPage());
    }

    public function test_exists_and_subquery_where(): void
    {
        $this->assertTrue(DB::table('people')->where('id', 1)->exists());
        $this->assertTrue(DB::table('people')->where('id', 99)->doesntExist());
        $this->assertSame(
            ['Alice', 'bob'],
            DB::table('people')
                ->whereExists(fn (Builder $query) => $query->from('articles')->whereColumn('articles.person_id', 'people.id'))
                ->orderBy('id')
                ->pluck('name')
                ->all(),
        );
    }

    // ---------------------------------------------------------------------
    // Transactions
    // ---------------------------------------------------------------------

    public function test_nested_transactions_use_savepoints(): void
    {
        DB::transaction(function (): void {
            DB::table('counters')->insert(['code' => 'outer']);

            try {
                DB::transaction(function (): void {
                    DB::table('counters')->insert(['code' => 'inner']);
                    throw new \RuntimeException('rollback inner');
                });
            } catch (\RuntimeException) {
            }

            DB::table('counters')->insert(['code' => 'after']);
        });

        $this->assertSame(['after', 'outer'], DB::table('counters')->orderBy('code')->pluck('code')->all());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_connection_is_usable_after_a_failed_statement_in_a_savepoint(): void
    {
        DB::transaction(function (): void {
            DB::table('counters')->insert(['code' => 'kept']);

            try {
                DB::transaction(function (): void {
                    DB::table('counters')->insert(['code' => 'kept']);
                });
                $this->fail('Duplicate key should throw.');
            } catch (QueryException) {
            }

            // PostgreSQL aborts the whole transaction unless the savepoint
            // was rolled back; this statement proves it was.
            DB::table('counters')->insert(['code' => 'next']);
        });

        $this->assertSame(2, DB::table('counters')->count());
    }

    public function test_query_exception_carries_sql_and_bindings(): void
    {
        try {
            DB::table('missing_table')->where('id', 5)->get();
            $this->fail('Expected a QueryException.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('missing_table', $exception->getMessage());
            $this->assertSame([5], $exception->bindings);
        }
    }

    // ---------------------------------------------------------------------
    // Streaming
    // ---------------------------------------------------------------------

    public function test_cursor_and_chunk_by_id(): void
    {
        $names = [];

        foreach (DB::table('people')->orderBy('id')->cursor() as $row) {
            $names[] = $row['name'];
            // Running another query while iterating must work (buffered).
            DB::table('articles')->where('person_id', $row['id'])->count();
        }

        $this->assertSame(['Alice', 'bob', 'Carol'], $names);

        $chunks = [];
        DB::table('people')->chunkById(2, function ($rows) use (&$chunks): void {
            $chunks[] = $rows->pluck('id')->all();
        });

        $this->assertSame([[1, 2], [3]], $chunks);
    }
}

#[Table('accounts')]
#[PrimaryKey('account_no')]
#[Fillable(['name'])]
class DriverAccount extends Model
{
}

#[Table('order')]
#[Fillable(['group', 'key', 'user'])]
class DriverOrder extends Model
{
}
