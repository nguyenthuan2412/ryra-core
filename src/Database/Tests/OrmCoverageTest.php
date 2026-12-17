<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PDOException;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Relations\HasManyThrough;
use Ryra\Core\Database\Relations\HasOneThrough;
use Ryra\Core\Database\Relations\MorphMany;
use Ryra\Core\Database\Relations\MorphTo;
use Ryra\Core\Event\EventDispatcher;
use Ryra\Core\Pagination\Cursor;

/**
 * Every public ORM entry point that had no direct test, run against the real
 * server of each driver (sqlite, sqlite file, MySQL, MariaDB, PostgreSQL).
 *
 * Where the dialects differ the exact SQL is asserted per driver, and the
 * query is then executed so the result proves the SQL is also *right*.
 */
class OrmCoverageTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('events', ['id' => 'id', 'at' => 'datetime', 'n' => 'int', 's' => 'string']);
        $this->createTable('docs', ['id' => 'id', 'tags' => 'json']);
        $this->createTable('countries', ['id' => 'id', 'name' => 'string']);
        $this->createTable('cov_users', [
            'id' => 'id', 'country_id' => 'int', 'name' => 'string', 'email' => 'string', 'password' => 'string',
        ]);
        $this->createTable('cov_posts', ['id' => 'id', 'user_id' => 'int', 'title' => 'string']);
        $this->createTable('cov_videos', ['id' => 'id', 'title' => 'string']);
        $this->createTable('cov_comments', [
            'id' => 'id', 'commentable_id' => 'int', 'commentable_type' => 'string', 'body' => 'string',
        ]);
        $this->createTable('cov_tags', ['id' => 'id', 'name' => 'string']);
        $this->createTable('cov_taggables', ['tag_id' => 'int', 'taggable_id' => 'int', 'taggable_type' => 'string']);
        $this->createTable('cov_roles', ['id' => 'id', 'name' => 'string']);
        $this->createTable('cov_role_user', ['user_id' => 'int', 'role_id' => 'int', 'level' => 'int']);
        $this->createTable('nums', ['id' => 'id', 'big' => 'bigint']);
    }

    /**
     * The same expected SQL for every driver, written with "double quotes".
     */
    private function sqlFor(string $sqlite, ?string $mysql = null, ?string $pgsql = null): string
    {
        return match ($this->driver()) {
            'mysql' => $mysql ?? str_replace('"', '`', $sqlite),
            'pgsql' => $pgsql ?? $sqlite,
            default => $sqlite,
        };
    }

    /**
     * @return list<string>
     */
    private function loggedQueries(callable $callback): array
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $callback();
        } finally {
            $log = array_column($connection->getQueryLog(), 'query');
            $connection->disableQueryLog();
        }

        return $log;
    }

    private function seedEvents(): void
    {
        DB::table('events')->insert([
            ['id' => 1, 'at' => '2024-03-05 10:30:00', 'n' => 1, 's' => 'apple'],
            ['id' => 2, 'at' => '2023-06-15 14:00:00', 'n' => 3, 's' => 'Banana'],
            ['id' => 3, 'at' => '2025-12-25 08:00:00', 'n' => 5, 's' => 'cherry'],
        ]);
    }

    private function seedGraph(): void
    {
        DB::table('countries')->insert([['id' => 1, 'name' => 'VN'], ['id' => 2, 'name' => 'JP'], ['id' => 3, 'name' => 'Empty']]);
        DB::table('cov_users')->insert([
            ['id' => 1, 'country_id' => 1, 'name' => 'An', 'email' => 'an@x.test', 'password' => 'p1'],
            ['id' => 2, 'country_id' => 1, 'name' => 'Binh', 'email' => 'binh@x.test', 'password' => 'p2'],
            ['id' => 3, 'country_id' => 2, 'name' => 'Chi', 'email' => 'chi@x.test', 'password' => 'p3'],
        ]);
        DB::table('cov_posts')->insert([
            ['id' => 1, 'user_id' => 1, 'title' => 'P1'],
            ['id' => 2, 'user_id' => 1, 'title' => 'P2'],
            ['id' => 3, 'user_id' => 3, 'title' => 'P3'],
            ['id' => 4, 'user_id' => 99, 'title' => 'Orphan'],
        ]);
        DB::table('cov_videos')->insert([['id' => 1, 'title' => 'V1'], ['id' => 2, 'title' => 'V2']]);
        DB::table('cov_comments')->insert([
            ['id' => 1, 'commentable_id' => 1, 'commentable_type' => CovPost::class, 'body' => 'on P1'],
            ['id' => 2, 'commentable_id' => 1, 'commentable_type' => CovVideo::class, 'body' => 'on V1'],
            ['id' => 3, 'commentable_id' => 3, 'commentable_type' => CovPost::class, 'body' => 'on P3'],
            ['id' => 4, 'commentable_id' => 1, 'commentable_type' => \stdClass::class, 'body' => 'not a model'],
            ['id' => 5, 'commentable_id' => 1, 'commentable_type' => 'Nope\\Missing', 'body' => 'unknown class'],
            ['id' => 6, 'commentable_id' => 42, 'commentable_type' => CovPost::class, 'body' => 'dangling'],
            ['id' => 7, 'commentable_id' => 2, 'commentable_type' => CovVideo::class, 'body' => 'on V2'],
        ]);
        DB::table('cov_tags')->insert([['id' => 1, 'name' => 'php'], ['id' => 2, 'name' => 'sql'], ['id' => 3, 'name' => 'idle']]);
        DB::table('cov_taggables')->insert([
            ['tag_id' => 1, 'taggable_id' => 1, 'taggable_type' => CovPost::class],
            ['tag_id' => 2, 'taggable_id' => 1, 'taggable_type' => CovPost::class],
            ['tag_id' => 1, 'taggable_id' => 2, 'taggable_type' => CovVideo::class],
            ['tag_id' => 2, 'taggable_id' => 3, 'taggable_type' => CovPost::class],
        ]);
        DB::table('cov_roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'editor']]);
        DB::table('cov_role_user')->insert([
            ['user_id' => 1, 'role_id' => 1, 'level' => 9],
            ['user_id' => 1, 'role_id' => 2, 'level' => 5],
            ['user_id' => 3, 'role_id' => 2, 'level' => 1],
        ]);
        static::syncSequences(DB::connection());
    }

    /* ------------------------------------------------------------------
     * Builder: or* date wheres
     * ---------------------------------------------------------------- */

    public function test_or_date_part_wheres_compile_per_driver_and_match_rows(): void
    {
        $this->seedEvents();

        $query = DB::table('events')->where('id', 0)->orWhereDay('at', 5);
        $this->assertSame($this->sqlFor(
            'select * from "events" where "id" = ? or cast(strftime(\'%d\', "at") as integer) = ?',
            'select * from `events` where `id` = ? or day(`at`) = ?',
            'select * from "events" where "id" = ? or extract(day from "at") = ?',
        ), $query->toSql());
        $this->assertSame([0, 5], $query->getBindings());
        $this->assertSame([1], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        $query = DB::table('events')->where('id', 0)->orWhereMonth('at', 6);
        $this->assertStringEndsWith($this->sqlFor(
            'or cast(strftime(\'%m\', "at") as integer) = ?',
            'or month(`at`) = ?',
            'or extract(month from "at") = ?',
        ), $query->toSql());
        $this->assertSame([2], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        $query = DB::table('events')->where('id', 0)->orWhereYear('at', '>=', 2024)->orderBy('id');
        $this->assertStringContainsString($this->sqlFor(
            'or cast(strftime(\'%Y\', "at") as integer) >= ?',
            'or year(`at`) >= ?',
            'or extract(year from "at") >= ?',
        ), $query->toSql());
        $this->assertSame([1, 3], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        $query = DB::table('events')->where('id', 0)->orWhereTime('at', '<', '12:00:00')->orderBy('id');
        $this->assertStringContainsString($this->sqlFor(
            'or strftime(\'%H:%M:%S\', "at") < ?',
            'or time(`at`) < ?',
            'or cast("at" as time) < ?',
        ), $query->toSql());
        $this->assertSame([1, 3], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        // Combined with "and" groups: (id = 0 or day = 25) and n > 1
        $this->assertSame(1, DB::table('events')
            ->where(fn (Builder $q) => $q->where('id', 0)->orWhereDay('at', 25))
            ->where('n', '>', 1)
            ->count());
    }

    public function test_or_not_between_and_like_variants_per_driver(): void
    {
        $this->seedEvents();

        $query = DB::table('events')->where('id', 0)->orWhereNotBetween('n', [2, 4])->orderBy('id');
        $this->assertSame(
            $this->sqlFor('select * from "events" where "id" = ? or "n" not between ? and ? order by "id" asc'),
            $query->toSql(),
        );
        $this->assertSame([1, 3], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        // Case-insensitive by default on every driver (ILIKE on PostgreSQL).
        $query = DB::table('events')->where('id', 0)->orWhereNotLike('s', 'A%')->orderBy('id');
        $this->assertSame($this->sqlFor(
            'select * from "events" where "id" = ? or "s" not like ? escape \'\\\' order by "id" asc',
            'select * from `events` where `id` = ? or `s` not like ? order by `id` asc',
            'select * from "events" where "id" = ? or "s" not ilike ? order by "id" asc',
        ), $query->toSql());
        $this->assertSame([2, 3], $query->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(1, DB::table('events')->whereLike('s', 'b%')->count());

        // Case-sensitive: GLOB on SQLite, binary comparison on MySQL, LIKE on PostgreSQL.
        $query = DB::table('events')->whereLike('s', 'b%', true);
        $this->assertSame($this->sqlFor(
            'select * from "events" where "s" glob ?',
            'select * from `events` where `s` like cast(? as binary)',
            'select * from "events" where "s" like ?',
        ), $query->toSql());
        $this->assertSame([$this->driver() === 'sqlite' ? 'b*' : 'b%'], $query->getBindings());
        $this->assertSame(0, $query->count());
        $this->assertSame(1, DB::table('events')->whereLike('s', 'B%', true)->count());
        $this->assertSame(2, DB::table('events')->whereNotLike('s', 'B%', true)->count());
    }

    /* ------------------------------------------------------------------
     * Builder: or* JSON wheres
     * ---------------------------------------------------------------- */

    public function test_or_json_wheres_compile_per_driver_and_match_rows(): void
    {
        DB::table('docs')->insert([
            ['id' => 1, 'tags' => json_encode(['php', 'sql'])],
            ['id' => 2, 'tags' => json_encode(['go'])],
            ['id' => 3, 'tags' => json_encode(['rust', 'php'])],
            ['id' => 4, 'tags' => json_encode([])],
        ]);
        $ids = fn (Builder $q): array => $q->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $query = DB::table('docs')->where('id', 0)->orWhereJsonDoesntContain('tags', 'php');
        $this->assertSame($this->sqlFor(
            'select * from "docs" where "id" = ? or not exists (select 1 from json_each("tags") where json_each.value = ?)',
            'select * from `docs` where `id` = ? or not json_contains(`tags`, ?)',
            'select * from "docs" where "id" = ? or not (("tags")::jsonb @> ?::jsonb)',
        ), $query->toSql());
        $this->assertSame([0, $this->driver() === 'sqlite' ? 'php' : '"php"'], $query->getBindings());
        $this->assertSame([2, 4], $ids($query));

        $query = DB::table('docs')->where('id', 0)->orWhereJsonLength('tags', '>', 1);
        $this->assertSame($this->sqlFor(
            'select * from "docs" where "id" = ? or json_array_length("tags") > ?',
            'select * from `docs` where `id` = ? or json_length(`tags`) > ?',
            'select * from "docs" where "id" = ? or jsonb_array_length(("tags")::jsonb) > ?',
        ), $query->toSql());
        $this->assertSame([1, 3], $ids($query));

        $query = DB::table('docs')->where('id', 0)->orWhereJsonOverlaps('tags', ['go', 'rust']);
        $this->assertSame($this->sqlFor(
            'select * from "docs" where "id" = ? or exists (select 1 from json_each("tags") where json_each.value in (?, ?))',
            'select * from `docs` where `id` = ? or json_overlaps(`tags`, ?)',
            'select * from "docs" where "id" = ? or exists (select 1 from jsonb_array_elements(("tags")::jsonb) e, jsonb_array_elements(?::jsonb) v where e = v)',
        ), $query->toSql());
        $this->assertSame([2, 3], $ids($query));

        $query = DB::table('docs')->where('id', 0)->orWhereJsonDoesntOverlap('tags', ['php']);
        $this->assertStringContainsString($this->sqlFor(
            'or not exists (select 1 from json_each("tags") where json_each.value in (?))',
            'or not json_overlaps(`tags`, ?)',
            'or not exists (select 1 from jsonb_array_elements(("tags")::jsonb) e, jsonb_array_elements(?::jsonb) v where e = v)',
        ), $query->toSql());
        $this->assertSame([2, 4], $ids($query));

        // Unicode values survive the JSON encoding of the bindings.
        DB::table('docs')->insert(['id' => 5, 'tags' => json_encode(['tiếng việt', '😀'], JSON_UNESCAPED_UNICODE)]);
        $this->assertSame([5], $ids(DB::table('docs')->whereJsonContains('tags', '😀')));
        $this->assertSame([5], $ids(DB::table('docs')->whereJsonContains('tags', 'tiếng việt')));
        $this->assertSame([5], $ids(DB::table('docs')->whereJsonOverlaps('tags', ['x', '😀'])));
    }

    /* ------------------------------------------------------------------
     * Builder: nesting, subqueries, right joins
     * ---------------------------------------------------------------- */

    public function test_where_nested_and_or_where_sub(): void
    {
        $this->seedEvents();

        $query = DB::table('events')
            ->where('n', '>', 4)
            ->whereNested(fn (Builder $q) => $q->where('s', 'apple')->orWhere('s', 'Banana'), 'or')
            ->orderBy('id');
        $this->assertSame(
            $this->sqlFor('select * from "events" where "n" > ? or ("s" = ? or "s" = ?) order by "id" asc'),
            $query->toSql(),
        );
        $this->assertSame([4, 'apple', 'Banana'], $query->getBindings());
        $this->assertSame([1, 2, 3], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        $query = DB::table('events')->where('id', 0)
            ->orWhereSub('n', '=', fn (Builder $q) => $q->from('events')->selectRaw('max(n)'));
        $this->assertSame(
            $this->sqlFor('select * from "events" where "id" = ? or "n" = (select max(n) from "events")'),
            $query->toSql(),
        );
        $this->assertSame([3], $query->pluck('id')->map(fn ($id) => (int) $id)->all());

        $this->expectException(\InvalidArgumentException::class);
        DB::table('events')->orWhereSub('n', '; drop', fn (Builder $q) => $q->from('events'));
    }

    public function test_right_join_variants_keep_unmatched_right_rows(): void
    {
        $this->seedGraph();

        $query = DB::table('cov_users')
            ->rightJoin('cov_posts', 'cov_users.id', '=', 'cov_posts.user_id')
            ->select('cov_posts.title', 'cov_users.name')
            ->orderBy('cov_posts.id');
        $this->assertSame($this->sqlFor(
            'select "cov_posts"."title", "cov_users"."name" from "cov_users" right join "cov_posts" '
            .'on "cov_users"."id" = "cov_posts"."user_id" order by "cov_posts"."id" asc'
        ), $query->toSql());
        $this->assertSame(
            [['P1', 'An'], ['P2', 'An'], ['P3', 'Chi'], ['Orphan', null]],
            array_map(fn ($r) => [$r['title'], $r['name']], $query->get()->all()),
        );

        $query = DB::table('cov_users')
            ->rightJoinWhere('cov_posts', 'cov_posts.title', '=', 'P3')
            ->where('cov_users.id', 3)
            ->select('cov_posts.title');
        $this->assertSame(
            $this->sqlFor('select "cov_posts"."title" from "cov_users" right join "cov_posts" on "cov_posts"."title" = ? where "cov_users"."id" = ?'),
            $query->toSql(),
        );
        $this->assertSame(['P3', 3], $query->getBindings());
        $this->assertSame(['P3'], $query->pluck('title')->all());

        $query = DB::table('cov_users')
            ->rightJoinSub(
                fn (Builder $q) => $q->from('cov_posts')->where('title', '!=', 'P2'),
                'p',
                'p.user_id',
                '=',
                'cov_users.id',
            )
            ->select('p.title', 'cov_users.name')
            ->orderBy('p.id');
        $this->assertSame($this->sqlFor(
            'select "p"."title", "cov_users"."name" from "cov_users" right join (select * from "cov_posts" where "title" != ?) as "p" '
            .'on "p"."user_id" = "cov_users"."id" order by "p"."id" asc'
        ), $query->toSql());
        $this->assertSame(['P1', 'P3', 'Orphan'], $query->pluck('title')->all());
        $this->assertSame(['P2'], $query->getJoinBindings());
    }

    /* ------------------------------------------------------------------
     * Builder: relation existence (or / doesnt)
     * ---------------------------------------------------------------- */

    public function test_or_where_has_where_doesnt_have_and_or_where_relation(): void
    {
        $this->seedGraph();
        $names = fn (Builder $q): array => $q->orderBy('id')->pluck('name')->all();

        $query = CovUser::query()->where('name', 'Binh')->orWhereHas('posts', fn (Builder $q) => $q->where('title', 'P3'));
        $this->assertSame($this->sqlFor(
            'select * from "cov_users" where "name" = ? or exists (select "cov_posts"."id" from "cov_posts" where "title" = ? '
            .'and "cov_posts"."user_id" = "cov_users"."id")'
        ), $query->toSql());
        $this->assertSame(['Binh', 'Chi'], $names($query));

        $query = CovUser::query()->whereDoesntHave('posts');
        $this->assertSame($this->sqlFor(
            'select * from "cov_users" where not exists (select "cov_posts"."id" from "cov_posts" where "cov_posts"."user_id" = "cov_users"."id")'
        ), $query->toSql());
        $this->assertSame(['Binh'], $names($query));

        $this->assertSame(
            ['Binh', 'Chi'],
            $names(CovUser::query()->whereDoesntHave('posts', fn (Builder $q) => $q->where('title', 'like', 'P1'))),
        );

        $query = CovUser::query()->where('name', 'Binh')->orWhereRelation('roles', 'name', 'admin');
        $this->assertStringContainsString($this->sqlFor(
            'or exists (select "cov_roles"."id" from "cov_roles" inner join "cov_role_user" on "cov_role_user"."role_id" = "cov_roles"."id"'
        ), $query->toSql());
        $this->assertSame(['An', 'Binh'], $names($query));

        // A self-referencing doesntHave in a has() count query with a callback
        $this->assertSame(['An'], $names(CovUser::query()->has('posts', '>=', 2)));
        $this->assertSame(['Binh'], $names(CovUser::query()->has('posts', '=', 0)));
    }

    /* ------------------------------------------------------------------
     * Builder: aggregate(), bindings, model plumbing
     * ---------------------------------------------------------------- */

    public function test_aggregate_method_and_function_whitelist(): void
    {
        $this->seedEvents();

        $this->assertSame(5, (int) DB::table('events')->aggregate('max', 'n'));
        $this->assertSame(1, (int) DB::table('events')->aggregate('MIN', 'n'));
        $this->assertSame(9, (int) DB::table('events')->aggregate('sum', 'n'));
        $this->assertEqualsWithDelta(3.0, (float) DB::table('events')->aggregate('avg', 'n'), 0.0001);
        $this->assertSame(3, DB::table('events')->aggregate('count'));
        $this->assertSame(2, DB::table('events')->where('n', '>', 1)->aggregate('count', 'id'));
        $this->assertSame(5, (int) DB::table('events')->aggregate('max', new Expression('n')));

        $log = $this->loggedQueries(fn () => DB::table('events')->aggregate('max', 'n'));
        $this->assertSame([$this->sqlFor('select max("n") as aggregate from "events"')], $log);

        $this->expectException(\InvalidArgumentException::class);
        DB::table('events')->aggregate('group_concat', 'n');
    }

    public function test_binding_getters_split_by_clause_and_run_in_order(): void
    {
        $this->seedGraph();

        $query = DB::table('cov_users')
            ->selectRaw('cov_users.name, count(cov_posts.id) as total')
            ->joinWhere('cov_posts', 'cov_posts.title', '!=', 'Orphan')
            ->join('cov_posts as p2', fn ($join) => $join->on('p2.user_id', '=', 'cov_users.id')->where('p2.title', '!=', 'zzz'))
            ->where('cov_users.id', '<', 10)
            ->groupBy('cov_users.name')
            ->havingRaw('count(cov_posts.id) > ?', [0])
            ->union(DB::table('cov_users')->selectRaw('name, 0 as total')->where('id', 2));

        $this->assertSame(['Orphan', 'zzz'], $query->getJoinBindings());
        $this->assertSame([0], $query->getHavingBindings());
        $this->assertSame([2], $query->getUnionBindings());
        $this->assertSame(['Orphan', 'zzz', 10, 0, 2], $query->getBindings());

        $rows = $query->get()->all();
        $this->assertCount(3, $rows);
        $this->assertContains('Binh', array_column($rows, 'name'));
    }

    public function test_builder_model_and_connection_plumbing(): void
    {
        $this->seedGraph();

        $plain = DB::table('cov_users');
        $this->assertNull($plain->getModel());
        $this->assertSame('cov_users.name', $plain->qualifyColumn('name'));
        $this->assertSame('x.name', $plain->qualifyColumn('x.name'));

        $model = new CovUser();
        $query = CovUser::query();
        $this->assertInstanceOf(CovUser::class, $query->getModel());
        $this->assertSame('cov_users.email', $query->qualifyColumn('email'));
        $this->assertSame($query, $plain->setModel($model) === $plain ? $query : null);
        $this->assertSame($model, $plain->getModel());

        // runSelect() returns the raw rows (arrays), never models.
        $rows = CovUser::query()->where('id', 1)->runSelect();
        $this->assertIsArray($rows[0]);
        $this->assertSame('An', $rows[0]['name']);

        // setConnection() moves the query to another connection (with its prefix).
        DB::addConnection('prefixed', ['prefix' => 'zz_'] + static::connectionConfigFor());
        $other = DB::connection('prefixed');
        $moved = DB::table('cov_users')->setConnection($other);
        $this->assertSame($other, $moved->getConnection());
        $this->assertSame($this->sqlFor('select * from "zz_cov_users"'), $moved->toSql());

        // setGlobalScopes(): scope wheres are grouped apart from the caller's
        // "or", so the scope can never be bypassed.
        $scoped = CovUser::query()->where('name', 'An')->orWhere('name', 'Chi')
            ->setGlobalScopes(['country' => fn (Builder $q) => $q->where('country_id', 1)]);
        $sql = $this->sqlFor('select * from "cov_users" where ("name" = ? or "name" = ?) and "country_id" = ?');
        $this->assertSame($sql, $scoped->toSql());
        $this->assertSame(['An', 'Chi', 1], $scoped->getBindings());
        $this->assertSame(['An'], $scoped->pluck('name')->all());

        // toSql()/getBindings() do not change the builder: a where added after
        // them is still grouped under the scope.
        $scoped->orWhere('name', 'Binh');
        $this->assertSame(
            $this->sqlFor('select * from "cov_users" where ("name" = ? or "name" = ? or "name" = ?) and "country_id" = ?'),
            $scoped->toSql(),
        );
        $this->assertSame(['An', 'Binh'], $scoped->orderBy('id')->pluck('name')->all());
        // pluck() selected its column for that call only.
        $this->assertStringStartsWith($this->sqlFor('select * from'), $scoped->toSql());
        $this->assertSame('An', $scoped->value('name'));
        $this->assertSame('An', $scoped->first(['name'])->name);
        $this->assertCount(5, $scoped->first()->getAttributes());

        // applyScopes() applies in place, once.
        $applied = (clone $scoped)->applyScopes();
        $this->assertSame($applied, $applied->applyScopes());
        $this->assertSame($scoped->toSql(), $applied->toSql());

        // Global scopes only act on model queries.
        $plainScoped = DB::table('cov_users')->setGlobalScopes(['x' => fn (Builder $q) => $q->where('id', 0)]);
        $this->assertSame($this->sqlFor('select * from "cov_users"'), $plainScoped->toSql());
    }

    public function test_dump_prints_sql_and_bindings_and_returns_the_builder(): void
    {
        $query = DB::table('events')->where('n', 7);

        ob_start();
        $result = $query->dump();
        $output = (string) ob_get_clean();

        $this->assertSame($query, $result);
        $this->assertStringContainsString($this->sqlFor('select * from "events" where "n" = ?'), $output);
        $this->assertStringContainsString('int(7)', $output);
    }

    /* ------------------------------------------------------------------
     * Model: serialization, ArrayAccess, hydration
     * ---------------------------------------------------------------- */

    public function test_hidden_and_visible_serialization(): void
    {
        $this->seedGraph();
        $user = CovUser::find(1);

        $this->assertSame(['password'], $user->getHidden());
        $this->assertSame([], $user->getVisible());
        $this->assertSame(['id', 'country_id', 'name', 'email'], array_keys($user->toArray()));

        // Un-hiding one attribute keeps every other attribute.
        $user->makeVisible('password');
        $this->assertSame(['id', 'country_id', 'name', 'email', 'password'], array_keys($user->toArray()));
        $this->assertSame([], $user->getHidden());

        $user->makeHidden(['password', 'email']);
        $this->assertSame(['id', 'country_id', 'name'], array_keys($user->toArray()));
        $this->assertSame(['password', 'email'], $user->getHidden());

        // setHidden() replaces the #[Hidden] list.
        $user->setHidden(['email']);
        $this->assertSame(['email'], $user->getHidden());
        $this->assertSame(['id', 'country_id', 'name', 'password'], array_keys($user->toArray()));

        // setVisible() is a whitelist.
        $user->setVisible(['name']);
        $this->assertSame(['name'], $user->getVisible());
        $this->assertSame(['name' => 'An'], $user->toArray());
        $user->makeVisible('id');
        $this->assertSame(['id', 'name'], array_keys($user->toArray()));

        // A fresh instance is not affected by another instance's changes.
        $this->assertSame(['id', 'country_id', 'name', 'email'], array_keys(CovUser::find(2)->toArray()));
    }

    public function test_attributes_and_relations_to_array_and_json(): void
    {
        $this->seedGraph();
        $user = CovUser::with(['posts', 'roles'])->where('id', 1)->first();

        $attributes = $user->attributesToArray();
        $this->assertArrayNotHasKey('posts', $attributes);
        $this->assertArrayNotHasKey('password', $attributes);
        $this->assertSame('An', $attributes['name']);

        $relations = $user->relationsToArray();
        $this->assertSame(['posts', 'roles'], array_keys($relations));
        $this->assertSame(['P1', 'P2'], array_column($relations['posts'], 'title'));
        $this->assertSame(['admin', 'editor'], array_column($relations['roles'], 'name'));

        $user->makeHidden('roles');
        $this->assertArrayNotHasKey('roles', $user->toArray());

        $json = json_decode($user->toJson(), true);
        $this->assertSame('An', $json['name']);
        $this->assertCount(2, $json['posts']);
        $this->assertSame($user->toArray(), $user->jsonSerialize());
    }

    public function test_array_access_reads_and_writes_attributes(): void
    {
        $this->seedGraph();
        $user = CovUser::find(1);

        $this->assertTrue(isset($user['name']));
        $this->assertFalse(isset($user['nope']));
        $this->assertSame('An', $user['name']);
        $this->assertNull($user['nope']);

        $user['name'] = 'Anh';
        $this->assertTrue($user->isDirty('name'));
        $this->assertTrue($user->save());
        $this->assertSame('Anh', DB::table('cov_users')->where('id', 1)->value('name'));

        unset($user['email']);
        $this->assertFalse(isset($user['email']));
        $this->assertFalse($user->hasAttribute('email'));

        // Relations are reachable through ArrayAccess too.
        $this->assertCount(2, $user['posts']);

        $iterated = [];
        foreach (CovUser::find(2) as $key => $value) {
            $iterated[$key] = $value;
        }
        $this->assertSame('Binh', $iterated['name']);
    }

    public function test_raw_attributes_and_hydration_from_rows(): void
    {
        $user = new CovUser();
        $user->setRawAttributes(['id' => 5, 'name' => 'Raw']);
        $this->assertTrue($user->isDirty('name'));
        $this->assertNull($user->getOriginal('name'));

        $user->setRawAttributes(['id' => 5, 'name' => 'Synced'], true);
        $this->assertFalse($user->isDirty());
        $this->assertSame('Synced', $user->getOriginal('name'));

        $retrieved = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->listen('model:'.CovUser::class.'.retrieved', function () use (&$retrieved): void {
            $retrieved++;
        });
        Model::setEventDispatcher($dispatcher);

        $one = CovUser::newFromBuilder(['id' => 1, 'name' => 'A']);
        $this->assertTrue($one->exists());
        $this->assertFalse($one->isDirty());
        $this->assertSame(1, $retrieved);

        $many = CovUser::hydrateRows([['id' => 2, 'name' => 'B'], ['id' => 3, 'name' => 'C']]);
        $this->assertCount(2, $many);
        $this->assertSame(['B', 'C'], [$many[0]->name, $many[1]->name]);
        $this->assertNotSame($many[0], $many[1]);
        $this->assertTrue($many[1]->exists());
        $this->assertSame(3, $retrieved);
        $this->assertSame([], CovUser::hydrateRows([]));

        // Hydrated models update by key, like fetched ones.
        $this->seedGraph();
        $hydrated = CovUser::newFromBuilder(DB::table('cov_users')->where('id', 3)->first());
        $hydrated->name = 'Chi 2';
        $this->assertTrue($hydrated->save());
        $this->assertSame('Chi 2', DB::table('cov_users')->where('id', 3)->value('name'));
    }

    public function test_table_name_qualified_columns_and_timestamp_round_trip(): void
    {
        $this->assertSame('cov_users', CovUser::getTableName());
        $this->assertSame('cov_users', (new CovUser())->getTable());
        $this->assertSame('cov_users.name', (new CovUser())->qualifyColumn('name'));
        $this->assertSame('t.name', (new CovUser())->qualifyColumn('t.name'));

        $stamp = (new CovUser())->freshTimestampString();
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamp);

        // The format is accepted (and returned unchanged) by every DATETIME type.
        DB::table('events')->insert(['id' => 9, 'at' => $stamp, 'n' => 0, 's' => '']);
        $this->assertSame($stamp, DB::table('events')->where('id', 9)->value('at'));
        $this->assertSame(1, DB::table('events')->where('at', $stamp)->count());
    }

    /* ------------------------------------------------------------------
     * Relations: eager loading of every kind
     * ---------------------------------------------------------------- */

    public function test_belongs_to_many_eager_loads_with_pivot_columns(): void
    {
        $this->seedGraph();

        $users = null;
        $log = $this->loggedQueries(function () use (&$users): void {
            $users = CovUser::with('roles')->orderBy('id')->get();
        });

        $this->assertCount(2, $log);
        $this->assertSame($this->sqlFor(
            'select "cov_roles".*, "cov_role_user"."user_id" as "pivot_user_id", "cov_role_user"."role_id" as "pivot_role_id", '
            .'"cov_role_user"."level" as "pivot_level" from "cov_roles" inner join "cov_role_user" '
            .'on "cov_role_user"."role_id" = "cov_roles"."id" where "cov_role_user"."user_id" in (1, 2, 3)'
        ), $log[1]);

        $this->assertSame(['admin', 'editor'], $users[0]->roles->pluck('name')->all());
        $this->assertEquals(['user_id' => 1, 'role_id' => 1, 'level' => 9], $users[0]->roles[0]->pivot);
        $this->assertSame(5, (int) $users[0]->roles[1]->pivot['level']);
        $this->assertInstanceOf(Collection::class, $users[1]->roles);
        $this->assertCount(0, $users[1]->roles);
        $this->assertSame(['editor'], $users[2]->roles->pluck('name')->all());

        // Pivot columns never leak into the related model's attributes.
        $this->assertArrayNotHasKey('pivot_level', $users[0]->roles[0]->getAttributes());
        $this->assertFalse($users[0]->roles[0]->isDirty());

        // The same related row under two parents is two distinct models.
        $this->assertNotSame($users[0]->roles[1], $users[2]->roles[0]);
        $this->assertSame(1, (int) $users[2]->roles[0]->pivot['level']);

        // Lazy access equals eager access.
        $this->assertSame(
            $users[0]->roles->pluck('name')->all(),
            CovUser::find(1)->roles->pluck('name')->all(),
        );
    }

    public function test_morph_to_eager_loads_each_type_once_and_ignores_non_model_types(): void
    {
        $this->seedGraph();

        $comments = null;
        $log = $this->loggedQueries(function () use (&$comments): void {
            $comments = CovComment::with('commentable')->orderBy('id')->get();
        });

        // 1 for comments + 1 per real model type (post, video); stdClass and
        // the missing class are never instantiated or queried.
        $this->assertCount(3, $log);
        $this->assertSame($this->sqlFor('select * from "cov_posts" where "cov_posts"."id" in (?, ?, ?)'), $log[1]);
        $this->assertSame($this->sqlFor('select * from "cov_videos" where "cov_videos"."id" in (?, ?)'), $log[2]);

        $byId = [];
        foreach ($comments as $comment) {
            $byId[(int) $comment->id] = $comment->commentable;
        }

        $this->assertInstanceOf(CovPost::class, $byId[1]);
        $this->assertSame('P1', $byId[1]->title);
        $this->assertInstanceOf(CovVideo::class, $byId[2]);
        $this->assertSame('V1', $byId[2]->title);
        $this->assertSame('P3', $byId[3]->title);
        $this->assertNull($byId[4]);
        $this->assertNull($byId[5]);
        $this->assertNull($byId[6]);
        $this->assertSame('V2', $byId[7]->title);

        // Lazy loading follows the same rules.
        $this->assertSame('V1', CovComment::find(2)->commentable->title);
        $this->assertNull(CovComment::find(4)->commentable);
        $this->assertNull(CovComment::find(5)->commentable);
        $this->assertNull(CovComment::find(6)->commentable);
    }

    public function test_morph_many_lazy_and_eager_are_scoped_by_type(): void
    {
        $this->seedGraph();

        $this->assertSame(['on P1'], CovPost::find(1)->comments->pluck('body')->all());
        $this->assertSame(['on V1'], CovVideo::find(1)->comments->pluck('body')->all());

        $posts = null;
        $log = $this->loggedQueries(function () use (&$posts): void {
            $posts = CovPost::with('comments')->orderBy('id')->get();
        });

        $this->assertCount(2, $log);
        $this->assertStringContainsString($this->sqlFor('"cov_comments"."commentable_type" = ?'), $log[1]);
        $this->assertSame(['on P1'], $posts[0]->comments->pluck('body')->all());
        $this->assertCount(0, $posts[1]->comments);
        $this->assertSame(['on P3'], $posts[2]->comments->pluck('body')->all());

        $videos = CovVideo::with('comments')->orderBy('id')->get();
        $this->assertSame(['on V2'], $videos[1]->comments->pluck('body')->all());

        // A comment of another type with the same id is not picked up.
        CovComment::create(['commentable_id' => 2, 'commentable_type' => CovRole::class, 'body' => 'role 2']);
        $this->assertCount(0, CovPost::find(2)->comments);
        $this->assertSame(['on V2'], CovVideo::find(2)->comments->pluck('body')->all());
    }

    public function test_morph_to_many_and_morphed_by_many(): void
    {
        $this->seedGraph();

        $this->assertSame(['php', 'sql'], CovPost::find(1)->tags->sortBy('id')->pluck('name')->values()->all());
        $this->assertSame(['php'], CovVideo::find(2)->tags->pluck('name')->all());

        $php = CovTag::find(1);
        $this->assertInstanceOf(BelongsToMany::class, $php->posts());
        $this->assertSame(['P1'], $php->posts->pluck('title')->all());
        $this->assertSame(['V2'], $php->videos->pluck('title')->all());

        $tags = CovTag::with(['posts', 'videos'])->orderBy('id')->get();
        $this->assertSame(['P1'], $tags[0]->posts->pluck('title')->all());
        $this->assertSame(['V2'], $tags[0]->videos->pluck('title')->all());
        $this->assertSame(['P1', 'P3'], $tags[1]->posts->sortBy('id')->pluck('title')->values()->all());
        $this->assertCount(0, $tags[1]->videos);
        $this->assertCount(0, $tags[2]->posts);

        // attach/detach through a morph pivot writes the type column.
        CovVideo::find(1)->tags()->attach(3);
        $this->assertSame(
            CovVideo::class,
            DB::table('cov_taggables')->where('tag_id', 3)->value('taggable_type'),
        );
        $this->assertSame(['V1'], CovTag::find(3)->videos->pluck('title')->all());
        $this->assertSame(1, CovVideo::find(1)->tags()->detach(3));
        $this->assertCount(0, CovTag::find(3)->videos);

        // whereHas through a morph pivot is scoped to the morph type.
        $this->assertSame(
            ['P1', 'P3'],
            CovPost::query()->whereHas('tags', fn (Builder $q) => $q->where('name', 'sql'))->orderBy('id')->pluck('title')->all(),
        );
    }

    public function test_has_many_through_and_has_one_through_eager_and_lazy(): void
    {
        $this->seedGraph();

        $countries = null;
        $log = $this->loggedQueries(function () use (&$countries): void {
            $countries = CovCountry::with(['posts', 'firstPost'])->orderBy('id')->get();
        });

        $this->assertCount(3, $log);
        $this->assertSame(['P1', 'P2'], $countries[0]->posts->pluck('title')->all());
        $this->assertSame(['P3'], $countries[1]->posts->pluck('title')->all());
        $this->assertCount(0, $countries[2]->posts);
        $this->assertSame('P1', $countries[0]->firstPost->title);
        $this->assertSame('P3', $countries[1]->firstPost->title);
        $this->assertNull($countries[2]->firstPost);

        $this->assertInstanceOf(HasManyThrough::class, $countries[0]->posts());
        $this->assertInstanceOf(HasOneThrough::class, $countries[0]->firstPost());
        $this->assertSame(['P1', 'P2'], CovCountry::find(1)->posts->pluck('title')->all());
        $this->assertNull(CovCountry::find(3)->firstPost);

        // Constrained through-relations in existence queries.
        $this->assertSame(
            ['JP'],
            CovCountry::query()->whereHas('posts', fn (Builder $q) => $q->where('title', 'P3'))->pluck('name')->all(),
        );
    }

    public function test_eager_load_with_no_keys_runs_no_query_and_handles_dangling_keys(): void
    {
        $this->seedGraph();
        DB::table('cov_posts')->insert(['id' => 5, 'user_id' => null, 'title' => 'No owner']);

        $log = $this->loggedQueries(function (): void {
            $posts = CovPost::with('user')->where('id', 5)->get();
            $this->assertNull($posts[0]->user);
        });
        $this->assertCount(1, $log);

        $posts = CovPost::with('user')->orderBy('id')->get();
        $this->assertSame('An', $posts[0]->user->name);
        $this->assertNull($posts[3]->user); // user_id 99 does not exist
        $this->assertNull($posts[4]->user);
        $this->assertInstanceOf(BelongsTo::class, $posts[0]->user());
        $this->assertInstanceOf(HasMany::class, $posts[0]->user->posts());
        $this->assertInstanceOf(MorphMany::class, $posts[0]->comments());
        $this->assertInstanceOf(MorphTo::class, (new CovComment())->commentable());
    }

    /* ------------------------------------------------------------------
     * Connection
     * ---------------------------------------------------------------- */

    public function test_connection_state_logging_and_server_version(): void
    {
        DB::addConnection('fresh', ['prefix' => 'pre_'] + static::connectionConfigFor());
        $connection = DB::connection('fresh');

        $this->assertSame('pre_', $connection->getPrefix());
        $this->assertFalse($connection->isConnected());
        $this->assertInstanceOf(\PDO::class, $connection->pdo());
        $this->assertTrue($connection->isConnected());
        $this->assertSame($connection->pdo(), $connection->pdo());

        $this->assertFalse($connection->inTransaction());
        $connection->transaction(function (Connection $c): void {
            $this->assertTrue($c->inTransaction());
        });
        $this->assertFalse($connection->inTransaction());

        $connection->enableQueryLog();
        $connection->select('select 1 as n');
        $this->assertCount(1, $connection->getQueryLog());
        $connection->flushQueryLog();
        $this->assertSame([], $connection->getQueryLog());
        $connection->select('select 2 as n');
        $this->assertCount(1, $connection->getQueryLog());
        $connection->disableQueryLog();
        $connection->select('select 3 as n');
        $this->assertSame([], $connection->getQueryLog());

        $version = $connection->serverVersion();
        match (true) {
            $this->driver() === 'sqlite' => $this->assertMatchesRegularExpression('/^3\.\d+\.\d+/', $version),
            $this->isMariaDb() => $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+-MariaDB/i', $version),
            $this->driver() === 'mysql' => $this->assertMatchesRegularExpression('/^8\.\d+\.\d+/', $version),
            default => $this->assertMatchesRegularExpression('/^\d+(\.\d+)?/', $version),
        };

        $connection->disconnect();
        $this->assertFalse($connection->isConnected());
        $this->assertSame([['n' => 4]], array_map(
            fn ($row) => ['n' => (int) $row['n']],
            $connection->select('select 4 as n'),
        ));
    }

    public function test_run_returns_an_executed_statement_and_wraps_errors(): void
    {
        $connection = DB::connection();

        $statement = $connection->run('select ? as v', [7]);
        $this->assertInstanceOf(\PDOStatement::class, $statement);
        $this->assertSame(7, (int) $statement->fetch(\PDO::FETCH_ASSOC)['v']);

        try {
            $connection->run('select * from table_that_does_not_exist where a = ?', [1]);
            $this->fail('A missing table must raise a QueryException.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('table_that_does_not_exist', $exception->sql);
            $this->assertSame([1], $exception->bindings);
            $this->assertInstanceOf(PDOException::class, $exception->getPrevious());
            $this->assertFalse(Connection::isConcurrencyError($exception));
        }
    }

    public function test_is_concurrency_error_classifies_sqlstates_and_messages(): void
    {
        $withState = static function (string $state, string $message = 'x'): PDOException {
            $exception = new PDOException($message);
            $exception->errorInfo = [$state, 0, $message];

            return $exception;
        };

        $this->assertTrue(Connection::isConcurrencyError($withState('40001')));
        $this->assertTrue(Connection::isConcurrencyError($withState('40P01')));
        $this->assertTrue(Connection::isConcurrencyError($withState('HY000', 'SQLSTATE[HY000]: General error: 5 database is locked')));
        $this->assertTrue(Connection::isConcurrencyError($withState('HY000', 'Deadlock found when trying to get lock')));
        $this->assertTrue(Connection::isConcurrencyError($withState('HY000', 'Lock wait timeout exceeded; try restarting transaction')));
        $this->assertTrue(Connection::isConcurrencyError(new QueryException('select 1', [], $withState('40001'))));
        $this->assertFalse(Connection::isConcurrencyError($withState('23000', 'Duplicate entry')));
        $this->assertFalse(Connection::isConcurrencyError(new \RuntimeException('deadlock found')));
    }

    /* ------------------------------------------------------------------
     * Data edge cases
     * ---------------------------------------------------------------- */

    public function test_bigint_values_beyond_double_precision_round_trip_exactly(): void
    {
        $values = [9007199254740993, PHP_INT_MAX, PHP_INT_MIN + 1, -9007199254740993];

        foreach ($values as $i => $value) {
            DB::table('nums')->insert(['id' => $i + 1, 'big' => $value]);
        }

        foreach ($values as $i => $value) {
            $this->assertSame($value, (int) DB::table('nums')->where('id', $i + 1)->value('big'), 'value '.$value);
            $this->assertSame((string) $value, (string) DB::table('nums')->where('id', $i + 1)->value('big'));
            // Lookups by the exact value hit only that row (no float rounding).
            $this->assertSame(1, DB::table('nums')->where('big', $value)->count(), 'lookup '.$value);
        }

        $this->assertSame(0, DB::table('nums')->where('big', 9007199254740992)->count());
        $this->assertSame([1], DB::table('nums')->whereIn('big', [9007199254740993, 1])->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([1], DB::table('nums')->whereIntegerInRaw('big', [9007199254740993])->pluck('id')->map(fn ($id) => (int) $id)->all());

        static::syncSequences(DB::connection());
        $id = DB::table('nums')->insertGetId(['big' => PHP_INT_MAX]);
        $this->assertSame(5, (int) $id);
        $this->assertSame(PHP_INT_MAX, (int) DB::table('nums')->where('id', $id)->value('big'));
    }

    public function test_unicode_and_emoji_round_trip_and_compare(): void
    {
        $values = ['Tiếng Việt có dấu', '😀 emoji 🚀', '中文字符', "quote ' and \" and \\ backslash", 'ﬁ ligature'];

        foreach ($values as $i => $value) {
            DB::table('events')->insert(['id' => $i + 1, 'at' => '2024-01-01 00:00:00', 'n' => $i, 's' => $value]);
        }

        foreach ($values as $i => $value) {
            $this->assertSame($value, DB::table('events')->where('id', $i + 1)->value('s'));
            $this->assertSame([$i + 1], DB::table('events')->where('s', $value)->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        $this->assertSame(1, DB::table('events')->whereLike('s', '%🚀%')->count());
        $this->assertSame(1, DB::table('events')->whereLike('s', '%Việt%', true)->count());
        // Backslash is the LIKE escape character on every driver.
        $this->assertSame(1, DB::table('events')->where('s', 'like', '%\\\\%')->count());
        $this->assertSame(1, DB::table('events')->whereLike('s', '%\\\\%', true)->count());

        // JSON keeps unicode unescaped or escaped equivalently.
        DB::table('docs')->insert(['id' => 1, 'tags' => json_encode(['Việt', '😀'], JSON_UNESCAPED_UNICODE)]);
        $this->assertSame(['Việt', '😀'], json_decode((string) DB::table('docs')->where('id', 1)->value('tags'), true));
    }

    public function test_like_escapes_mean_the_same_on_every_driver(): void
    {
        DB::table('events')->insert([
            ['id' => 1, 'at' => '2024-01-01 00:00:00', 'n' => 0, 's' => '100%'],
            ['id' => 2, 'at' => '2024-01-01 00:00:00', 'n' => 0, 's' => '1000'],
            ['id' => 3, 'at' => '2024-01-01 00:00:00', 'n' => 0, 's' => 'a_b'],
            ['id' => 4, 'at' => '2024-01-01 00:00:00', 'n' => 0, 's' => 'axb'],
            ['id' => 5, 'at' => '2024-01-01 00:00:00', 'n' => 0, 's' => 'A*B?[c]'],
        ]);
        $ids = fn (Builder $q): array => $q->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $query = DB::table('events')->where('s', 'like', '100\\%');
        $this->assertSame($this->sqlFor(
            'select * from "events" where "s" like ? escape \'\\\'',
            'select * from `events` where `s` like ?',
            'select * from "events" where "s" like ?',
        ), $query->toSql());
        $this->assertSame([1], $ids($query));
        $this->assertSame([1, 2], $ids(DB::table('events')->where('s', 'like', '100%')));
        $this->assertSame([3], $ids(DB::table('events')->where('s', 'like', 'a\\_b')));
        $this->assertSame([3, 4], $ids(DB::table('events')->where('s', 'like', 'a_b')));
        $this->assertSame([2, 4], $ids(DB::table('events')->where('s', 'not like', '%\\%%')->where('s', 'not like', 'a\\_%')->where('id', '<', 5)));

        // Same through whereLike(), case-insensitive and case-sensitive.
        $this->assertSame([3], $ids(DB::table('events')->whereLike('s', 'A\\_B')));
        $this->assertSame([3], $ids(DB::table('events')->whereLike('s', 'a\\_b', true)));
        $this->assertSame([], $ids(DB::table('events')->whereLike('s', 'A\\_B', true)));
        $this->assertSame([1], $ids(DB::table('events')->whereLike('s', '%\\%', true)));
        // GLOB metacharacters in the value are literals.
        $this->assertSame([5], $ids(DB::table('events')->whereLike('s', 'A*B?[c]', true)));
        $this->assertSame([], $ids(DB::table('events')->whereLike('s', 'A*B?[d]', true)));
    }

    public function test_cursor_paginate_rejects_a_null_cursor_value_explicitly(): void
    {
        $this->seedEvents();

        $page = DB::table('events')->orderBy('id')->cursorPaginate(2, cursor: new Cursor(['id' => 1]));
        $this->assertSame([2, 3], array_map(fn ($row) => (int) $row['id'], $page->getData()->all()));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('NULL value in [id]');
        DB::table('events')->orderBy('id')->cursorPaginate(2, cursor: new Cursor(['id' => null]));
    }
}

#[Table('countries')]
class CovCountry extends Model
{
    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(CovPost::class, CovUser::class, 'country_id', 'user_id');
    }

    public function firstPost(): HasOneThrough
    {
        return $this->hasOneThrough(CovPost::class, CovUser::class, 'country_id', 'user_id');
    }
}

#[Table('cov_users')]
#[Fillable(['name', 'email', 'password', 'country_id'])]
#[Hidden(['password'])]
class CovUser extends Model
{
    public function posts(): HasMany
    {
        return $this->hasMany(CovPost::class, 'user_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(CovRole::class, 'cov_role_user', 'user_id', 'role_id')->withPivot('level');
    }
}

#[Table('cov_posts')]
#[Fillable(['user_id', 'title'])]
class CovPost extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(CovUser::class, 'user_id');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(CovComment::class, 'commentable');
    }

    public function tags(): BelongsToMany
    {
        return $this->morphToMany(CovTag::class, 'taggable', 'cov_taggables', 'taggable_id', 'tag_id');
    }
}

#[Table('cov_videos')]
class CovVideo extends Model
{
    public function comments(): MorphMany
    {
        return $this->morphMany(CovComment::class, 'commentable');
    }

    public function tags(): BelongsToMany
    {
        return $this->morphToMany(CovTag::class, 'taggable', 'cov_taggables', 'taggable_id', 'tag_id');
    }
}

#[Table('cov_comments')]
#[Fillable(['commentable_id', 'commentable_type', 'body'])]
class CovComment extends Model
{
    public function commentable(): MorphTo
    {
        return $this->morphTo('commentable');
    }
}

#[Table('cov_tags')]
class CovTag extends Model
{
    public function posts(): BelongsToMany
    {
        return $this->morphedByMany(CovPost::class, 'taggable', 'cov_taggables', 'tag_id', 'taggable_id');
    }

    public function videos(): BelongsToMany
    {
        return $this->morphedByMany(CovVideo::class, 'taggable', 'cov_taggables', 'tag_id', 'taggable_id');
    }
}

#[Table('cov_roles')]
class CovRole extends Model
{
}
