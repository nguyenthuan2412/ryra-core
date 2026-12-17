<?php

declare(strict_types=1);

namespace Ryra\Core\Pagination\Tests;

use Ryra\Core\Database\DB;
use Ryra\Core\Database\Tests\DatabaseTestCase;
use Ryra\Core\Pagination\Cursor;
use Ryra\Core\Pagination\CursorPaginator;

/**
 * Cursor encoding plus keyset pagination against a real database (the
 * driver chosen by DB_TEST_DRIVER: sqlite, mysql or pgsql).
 */
class CursorPaginationTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('posts', ['id' => 'id', 'created_at' => 'string', 'title' => 'string']);

        $rows = [];

        // Two posts per day so created_at alone is not unique.
        for ($id = 1; $id <= 25; $id++) {
            $rows[] = ['id' => $id, 'created_at' => '2026-01-'.str_pad((string) intdiv($id + 1, 2), 2, '0', STR_PAD_LEFT), 'title' => 'p'.$id];
        }

        DB::table('posts')->insert($rows);
    }

    // =========================================================================
    // Cursor encode / decode
    // =========================================================================

    public function test_cursor_encode_decode_roundtrip(): void
    {
        $cursor = new Cursor(['id' => 100, 'created_at' => '2026-05-05'], true);
        $decoded = Cursor::fromEncoded($cursor->encode());

        $this->assertSame(100, $decoded->parameter('id'));
        $this->assertSame('2026-05-05', $decoded->parameter('created_at'));
        $this->assertTrue($decoded->pointsToNextItems());
        $this->assertFalse($decoded->pointsToPreviousItems());
    }

    public function test_cursor_encode_is_url_safe(): void
    {
        $encoded = (new Cursor(['id' => 1], true))->encode();
        $this->assertDoesNotMatchRegularExpression('/[+\/=]/', $encoded);
    }

    public function test_from_encoded_returns_null_for_empty_or_invalid(): void
    {
        $this->assertNull(Cursor::fromEncoded(null));
        $this->assertNull(Cursor::fromEncoded(''));
        $this->assertNull(Cursor::fromEncoded('not-a-valid-cursor'));
    }

    // =========================================================================
    // Generated SQL
    // =========================================================================

    public function test_default_order_by_primary_key_when_none_given(): void
    {
        DB::connection()->enableQueryLog();

        DB::table('posts')->cursorPaginate(10, 'cursor', '', 'id');

        $sql = DB::connection()->getQueryLog()[0]['query'];
        $this->assertStringContainsString($this->quoted('order by "id" asc'), $sql);
        $this->assertStringContainsString('limit 11', $sql);
    }

    public function test_next_cursor_builds_keyset_where(): void
    {
        DB::connection()->enableQueryLog();

        $cursor = (new Cursor(['created_at' => '2026-01-05', 'id' => 9], true))->encode();
        DB::table('posts')->orderBy('created_at', 'desc')->orderBy('id', 'asc')
            ->cursorPaginate(10, 'cursor', $cursor);

        $log = DB::connection()->getQueryLog()[0];
        $this->assertStringContainsString(
            $this->quoted('("created_at" < ? or ("created_at" = ? and ("id" > ?)))'),
            $log['query'],
        );
        $this->assertStringContainsString($this->quoted('order by "created_at" desc, "id" asc'), $log['query']);
        $this->assertSame(['2026-01-05', '2026-01-05', 9], $log['bindings']);
    }

    public function test_previous_cursor_reverses_order_direction(): void
    {
        DB::connection()->enableQueryLog();

        $cursor = (new Cursor(['created_at' => '2026-01-05', 'id' => 9], false))->encode();
        DB::table('posts')->orderBy('created_at', 'desc')->orderBy('id', 'asc')
            ->cursorPaginate(10, 'cursor', $cursor);

        $sql = DB::connection()->getQueryLog()[0]['query'];
        $this->assertStringContainsString($this->quoted('order by "created_at" asc, "id" desc'), $sql);
        $this->assertStringContainsString($this->quoted('("created_at" > ? or ("created_at" = ? and ("id" < ?)))'), $sql);
    }

    public function test_raw_ordering_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        DB::table('posts')->orderByRaw('id desc')->cursorPaginate(5, 'cursor', '');
    }

    // =========================================================================
    // Walking the pages
    // =========================================================================

    public function test_first_page_detects_more_and_slices(): void
    {
        $paginator = DB::table('posts')->orderBy('id')->cursorPaginate(10, 'cursor', '');

        $this->assertInstanceOf(CursorPaginator::class, $paginator);
        $this->assertCount(10, $paginator->getData());
        $this->assertNull($paginator->previousCursor());
        $this->assertTrue($paginator->nextCursor()->pointsToNextItems());
        $this->assertSame(10, (int) $paginator->nextCursor()->parameter('id'));
    }

    public function test_walks_every_row_forward_and_back_with_a_non_unique_leading_column(): void
    {
        $base = fn () => DB::table('posts')->orderBy('created_at', 'desc')->orderBy('id', 'asc');

        $seen = [];
        $pages = [];
        $cursor = '';

        do {
            $page = $base()->cursorPaginate(7, 'cursor', $cursor);
            $ids = array_map(fn ($row) => (int) $row['id'], $page->getData()->all());
            $pages[] = $ids;
            array_push($seen, ...$ids);
            $cursor = $page->nextCursor()?->encode();
        } while ($cursor !== null);

        // Every row exactly once, in "created_at desc, id asc" order.
        $expected = DB::table('posts')->orderBy('created_at', 'desc')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame($expected, $seen);
        $this->assertCount(4, $pages);

        // Going back from the last page returns the third page unchanged.
        $previous = $base()->cursorPaginate(7, 'cursor', $page->previousCursor()->encode());
        $this->assertSame($pages[2], array_map(fn ($row) => (int) $row['id'], $previous->getData()->all()));
        $this->assertNotNull($previous->nextCursor());
    }

    public function test_last_page_has_no_next_cursor(): void
    {
        $paginator = DB::table('posts')->where('id', '<=', 5)->orderBy('id')->cursorPaginate(10, 'cursor', '');

        $this->assertCount(5, $paginator->getData());
        $this->assertNull($paginator->nextCursor());
        $this->assertNull($paginator->previousCursor());
    }

    public function test_cursor_not_matching_the_ordering_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DB::table('posts')->orderBy('title')->cursorPaginate(5, 'cursor', (new Cursor(['id' => 3], true))->encode());
    }
}
