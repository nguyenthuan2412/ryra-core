<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use InvalidArgumentException;
use PDOException;
use Ryra\Core\Database\Attributes\SoftDeletes;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\JoinClause;

/**
 * Connection features (prefix, deadlock retry, statement cache bound) and
 * builder behaviours added with the grammar refactor, on every driver.
 */
class CoreBehaviourTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('notes', [
            'id' => 'id',
            'title' => 'string',
            'body' => 'string',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ]);

        DB::table('notes')->insert([
            ['id' => 1, 'title' => 'a'],
            ['id' => 2, 'title' => 'b'],
            ['id' => 3, 'title' => 'c'],
        ]);
    }

    public function test_table_prefix_is_applied_everywhere(): void
    {
        DB::addConnection('prefixed', ['prefix' => 'app_'] + static::connectionConfigFor());
        $connection = DB::connection('prefixed');

        $this->createTableOn($connection, 'items', ['id' => 'id', 'name' => 'string']);

        $connection->table('items')->insert(['name' => 'x']);
        $this->assertTrue($connection->hasTable('items'));
        $this->assertSame(['x'], $connection->table('items as i')->where('i.name', 'x')->pluck('i.name')->all());
        $this->assertSame(1, $connection->table('items')->join('items as other', 'other.id', '=', 'items.id')->count());
        $this->assertStringContainsString($this->quoted('"app_items"'), $connection->table('items')->toSql());
    }

    public function test_transaction_retries_concurrency_failures_only_up_to_the_attempt_limit(): void
    {
        $runs = 0;

        $result = DB::connection()->transaction(function (Connection $connection) use (&$runs): string {
            $runs++;
            $connection->table('notes')->where('id', 1)->update(['title' => 'try'.$runs]);

            if ($runs < 3) {
                $exception = new PDOException('Deadlock found when trying to get lock');
                $exception->errorInfo = ['40001', 1213, 'Deadlock'];

                throw $exception;
            }

            return 'done';
        }, 3);

        $this->assertSame('done', $result);
        $this->assertSame(3, $runs);
        $this->assertSame('try3', DB::table('notes')->where('id', 1)->value('title'));
        $this->assertSame(0, DB::connection()->transactionLevel());

        // Other errors are not retried.
        $runs = 0;

        try {
            DB::connection()->transaction(function () use (&$runs): void {
                $runs++;

                throw new \RuntimeException('boom');
            }, 5);
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $runs);
    }

    public function test_statement_cache_is_bounded(): void
    {
        DB::addConnection('tiny_cache', ['statement_cache_size' => 2] + static::connectionConfigFor());
        $connection = DB::connection('tiny_cache');

        foreach (range(1, 10) as $i) {
            $connection->select('select '.$i.' as n');
        }

        $statements = (new \ReflectionProperty(Connection::class, 'statements'))->getValue($connection);
        $this->assertSame(['select 9 as n', 'select 10 as n'], array_keys($statements));
    }

    public function test_insert_aligns_rows_with_different_columns(): void
    {
        DB::table('notes')->insert([
            ['title' => 'x'],
            ['title' => 'y', 'body' => 'has body'],
        ]);

        $this->assertSame(
            ['x' => null, 'y' => 'has body'],
            DB::table('notes')->whereIn('title', ['x', 'y'])->orderBy('title')->pluck('body', 'title')->all(),
        );
    }

    public function test_join_type_and_operator_are_validated(): void
    {
        foreach ([
            fn () => DB::table('notes')->join('notes as n2', 'n2.id', '=', 'notes.id', 'inner; drop table notes'),
            fn () => DB::table('notes')->join('notes as n2', fn (JoinClause $join) => $join->on('n2.id', 'or 1=1', 'notes.id')),
            fn () => DB::table('notes')->orderBy('id', 'sideways'),
        ] as $build) {
            try {
                $build();
                $this->fail('Accepted invalid SQL fragment.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(3, DB::table('notes')->leftJoin('notes as n2', 'n2.id', 'notes.id')->count());
    }

    public function test_builder_delete_on_a_soft_deleting_model_trashes_rows(): void
    {
        $this->assertSame(1, CoreNote::query()->where('id', 1)->delete());
        $this->assertNotNull(DB::table('notes')->where('id', 1)->value('deleted_at'));
        $this->assertSame(2, CoreNote::query()->count());

        $this->assertSame(1, CoreNote::query()->withTrashed()->where('id', 1)->forceDelete());
        $this->assertSame(0, DB::table('notes')->where('id', 1)->count());
    }

    public function test_destroy_without_listeners_uses_one_statement_and_still_soft_deletes(): void
    {
        DB::connection()->enableQueryLog();

        $this->assertSame(2, CoreNote::destroy([2, 3, 99]));
        $this->assertCount(1, DB::connection()->getQueryLog());
        $this->assertSame([1], CoreNote::query()->pluck("id")->map(fn ($id) => (int) $id)->all());
        $this->assertSame(3, DB::table('notes')->count());
    }

    public function test_delete_on_a_trashed_model_does_not_remove_the_row(): void
    {
        $note = CoreNote::find(1);
        $this->assertTrue($note->delete());
        $this->assertTrue($note->delete());
        $this->assertSame(1, DB::table('notes')->where('id', 1)->count());

        $this->assertTrue($note->forceDelete());
        $this->assertSame(0, DB::table('notes')->where('id', 1)->count());
    }

    public function test_only_relation_methods_are_lazy_loaded_as_properties(): void
    {
        $note = CoreNote::find(1);

        $this->assertNull($note->touchCounter);
        $this->assertSame(0, CoreNote::$touches);
    }

    public function test_chunk_stays_inside_an_existing_limit_and_offset(): void
    {
        $seen = [];

        DB::table('notes')->orderBy('id')->offset(1)->limit(2)->chunk(1, function ($rows) use (&$seen): void {
            foreach ($rows as $row) {
                $seen[] = (int) $row['id'];
            }
        });

        $this->assertSame([2, 3], $seen);
    }

    public function test_aggregates_ignore_ordering_and_respect_groups(): void
    {
        $this->assertSame(3, DB::table('notes')->orderBy('title')->count());
        $this->assertSame(3, DB::table('notes')->max('id'));
        $this->assertSame(6, DB::table('notes')->sum('id'));
        $this->assertSame(3, DB::table('notes')->groupBy('title')->count());
        $this->assertSame(6, DB::table('notes')->groupBy('title')->sum('id'));
        $this->assertTrue(DB::table('notes')->where('id', 1)->union(DB::table('notes')->where('id', 2))->exists());
        $this->assertSame(2, DB::table('notes')->where('id', 1)->union(DB::table('notes')->where('id', 2))->count());
    }
}

#[Table('notes')]
#[Timestamps]
#[SoftDeletes]
class CoreNote extends Model
{
    public static int $touches = 0;

    /** Not a relation: reading $note->touchCounter must never call it. */
    public function touchCounter(): int
    {
        return ++self::$touches;
    }
}
