<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Pagination\Cursor;

/**
 * The last branches line coverage found unexecuted on every driver.
 */
class CoverageEdgeTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('edge_owners', ['id' => 'id', 'name' => 'string']);
        $this->createTable('edge_pets', ['id' => 'id', 'owner_id' => 'int', 'name' => 'string']);
        $this->createTable('edge_tags', ['id' => 'id', 'name' => 'string']);
        $this->createTable('edge_owner_tag', ['owner_id' => 'int', 'tag_id' => 'int', 'note' => 'string']);
        $this->createTable('edge_words', ['id' => 'id', 's' => 'string']);
        $this->createTable('edge_noauto', ['id' => 'int', 'name' => 'string']);
    }

    private function seed(): void
    {
        DB::table('edge_owners')->insert([['id' => 1, 'name' => 'O1'], ['id' => 2, 'name' => 'O2']]);
        DB::table('edge_pets')->insert([
            ['id' => 1, 'owner_id' => 1, 'name' => 'Rex'],
            ['id' => 2, 'owner_id' => 1, 'name' => 'Tom'],
            ['id' => 3, 'owner_id' => 99, 'name' => 'Stray'],
        ]);
        DB::table('edge_tags')->insert([['id' => 1, 'name' => 't1'], ['id' => 2, 'name' => 't2'], ['id' => 3, 'name' => 't3']]);
        static::syncSequences(DB::connection());
    }

    public function test_only_public_parameterless_instance_methods_are_relations(): void
    {
        $owner = new EdgeOwner(['name' => 'x']);

        $this->assertNull($owner->hiddenRelation);
        $this->assertNull($owner->staticRelation);
        $this->assertNull($owner->relationWithArgument);
        $this->assertSame(0, EdgeOwner::$calls, 'none of them was called');
    }

    public function test_date_time_originals_compare_by_value(): void
    {
        $model = new EdgeOwner();
        $model->setRawAttributes(['at' => new \DateTimeImmutable('2024-01-01 10:00:00')], true);
        $model->setRawAttributes(['at' => new \DateTime('2024-01-01 10:00:00')]);
        $this->assertFalse($model->isDirty('at'));
        $model->setRawAttributes(['at' => new \DateTime('2024-01-01 10:00:01')]);
        $this->assertTrue($model->isDirty('at'));
    }

    public function test_nested_eager_loading_through_a_singular_relation(): void
    {
        $this->seed();

        $pets = EdgePet::with('owner.pets')->orderBy('id')->get();
        $this->assertSame(['Rex', 'Tom'], $pets[0]->owner->pets->pluck('name')->all());
        $this->assertSame($pets[0]->owner->pets->pluck('name')->all(), $pets[1]->owner->pets->pluck('name')->all());
        $this->assertNull($pets[2]->owner);
    }

    public function test_dto_eager_loading_nested_through_a_singular_relation(): void
    {
        $this->seed();

        $pets = EdgePet::query()->asClass(EdgePetDto::class, ['owner' => EdgeOwnerDto::class, 'owner.pets' => EdgePetDto::class])->orderBy('id')->get();
        $this->assertSame(['Rex', 'Tom'], array_map(fn ($p) => $p->name, $pets[0]->owner->pets));
        $this->assertNull($pets[2]->owner, 'dangling owner_id');

        // A DTO without the foreign key property cannot be matched: nothing is queried.
        $log = [];
        DB::connection()->listen(function (string $sql) use (&$log): void {
            $log[] = $sql;
        });
        $noKey = EdgePet::query()->asClass(EdgePetNoKeyDto::class, ['owner' => EdgeOwnerDto::class])->orderBy('id')->get();
        $this->assertCount(1, $log);
        $this->assertNull($noKey[0]->owner);

        // with() without a DTO for the relation.
        try {
            EdgeOwner::query()->with('pets')->asClass(EdgeOwnerDto::class)->get();
            $this->fail('missing dto');
        } catch (\RuntimeException $e) {
            $this->assertSame('Missing DTO class for relation [pets].', $e->getMessage());
        }

        try {
            EdgeOwner::query()->asClass('No\\Such\\Dto');
            $this->fail('missing class');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('asClass() target class [No\\Such\\Dto] does not exist.', $e->getMessage());
        }

        // Untyped DTO properties are selected as columns.
        $rows = DB::table('edge_pets')->asClass(EdgeUntypedDto::class)->orderBy('id')->get();
        $this->assertSame('Rex', $rows[0]->name);
    }

    public function test_relations_built_on_a_plain_table_query_are_rejected_clearly(): void
    {
        $this->seed();

        try {
            EdgeOwner::query()->whereHas('tablePets');
            $this->fail('whereHas');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to resolve the related model for [tablePets].', $e->getMessage());
        }

        // asClass() with a nested path under such a relation: the related
        // rows are empty, then the nested model cannot be resolved.
        try {
            EdgeOwner::query()->where('id', 2)->asClass(EdgeOwnerDto::class, ['tablePets' => EdgePetDto::class, 'tablePets.owner' => EdgeOwnerDto::class])->get();
            $this->fail('asClass');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to resolve the related model for [tablePets].', $e->getMessage());
        }
    }

    public function test_attach_with_shared_attributes_and_sync_with_null_pivot_values(): void
    {
        $this->seed();
        $owner = EdgeOwner::find(1);

        $owner->tags()->attach([1, 2], ['note' => 'shared']);
        $this->assertSame(['shared', 'shared'], DB::table('edge_owner_tag')->orderBy('tag_id')->pluck('note')->all());

        DB::table('edge_owner_tag')->where('tag_id', 2)->update(['note' => null]);
        $result = $owner->tags()->sync([1 => ['note' => 'shared'], 2 => ['note' => 'filled']]);
        $this->assertSame([2], $result['updated']);
        $this->assertSame('filled', DB::table('edge_owner_tag')->where('tag_id', 2)->value('note'));
    }

    public function test_eager_keys_that_are_neither_int_nor_string_are_matched(): void
    {
        $this->seed();

        $a = EdgePet::newFromBuilder(['id' => 10, 'owner_id' => 1.0, 'name' => 'Float']);
        $b = EdgePet::newFromBuilder(['id' => 11, 'owner_id' => 1.0, 'name' => 'Float2']);
        Model::eagerLoadRelations([$a, $b], ['owner']);
        $this->assertSame('O1', $a->owner->name);
        $this->assertSame('O1', $b->owner->name);
    }

    public function test_insert_get_id_without_a_generated_key_per_driver(): void
    {
        $id = DB::table('edge_noauto')->insertGetId(['name' => 'no key']);

        match ($this->driver()) {
            // RETURNING "id": the column is NULL.
            'pgsql' => $this->assertNull($id),
            // LAST_INSERT_ID() is 0 when no AUTO_INCREMENT value was generated.
            'mysql' => $this->assertSame(0, (int) $id),
            // Every SQLite table has a rowid.
            default => $this->assertSame(1, (int) $id),
        };
    }

    public function test_chunk_window_end_each_completion_and_dto_without_key(): void
    {
        foreach (range(1, 6) as $i) {
            DB::table('edge_words')->insert(['id' => $i, 's' => 'w'.$i]);
        }

        $pages = [];
        DB::table('edge_words')->orderBy('id')->limit(4)->chunk(2, function (Collection|array $rows) use (&$pages): void {
            $pages[] = count($rows);
        });
        $this->assertSame([2, 2], $pages);

        // 6 rows in pages of 3: the third fetch is empty and ends the loop.
        $pages = [];
        DB::table('edge_words')->orderBy('id')->chunk(3, function ($rows) use (&$pages): void {
            $pages[] = count($rows);
        });
        $this->assertSame([3, 3], $pages);

        $seen = 0;
        $this->assertTrue(DB::table('edge_words')->orderBy('id')->each(function () use (&$seen): void {
            $seen++;
        }, 4));
        $this->assertSame(6, $seen);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('column is not present in the query result');
        DB::table('edge_words')->asClass(EdgeWordNoIdDto::class)->chunkById(2, fn () => true);
    }

    public function test_cursor_paginate_without_a_request_service_and_empty_pages(): void
    {
        foreach (range(1, 3) as $i) {
            DB::table('edge_words')->insert(['id' => $i, 's' => 'w'.$i]);
        }

        // No "request" service: the first page.
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['id'], DB::table('edge_words')->orderBy('id')->cursorPaginate(2)->getData()->all()));

        // Past the end / before the start: empty pages have no cursors.
        $past = DB::table('edge_words')->orderBy('id')->cursorPaginate(2, cursor: new Cursor(['id' => 99]));
        $this->assertCount(0, $past->getData());
        $this->assertNull($past->previousCursor());

        $before = DB::table('edge_words')->orderBy('id')->cursorPaginate(2, cursor: new Cursor(['id' => 1], false));
        $this->assertCount(0, $before->getData());
        $this->assertNull($before->nextCursor());
    }

    public function test_escaped_glob_metacharacters_in_case_sensitive_like(): void
    {
        DB::table('edge_words')->insert([['id' => 1, 's' => 'a*b'], ['id' => 2, 's' => 'axb'], ['id' => 3, 's' => 'a?b'], ['id' => 4, 's' => 'a[b']]);

        $ids = fn (Builder $q) => $q->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([1], $ids(DB::table('edge_words')->whereLike('s', 'a\\*b', true)));
        $this->assertSame([3], $ids(DB::table('edge_words')->whereLike('s', 'a\\?b', true)));
        $this->assertSame([4], $ids(DB::table('edge_words')->whereLike('s', 'a\\[b', true)));
        $this->assertSame([1, 2, 3, 4], $ids(DB::table('edge_words')->whereLike('s', 'a_b', true)));
    }

    public function test_dd_dumps_and_exits(): void
    {
        $script = sys_get_temp_dir().'/ryra_dd_'.getmypid().'.php';
        file_put_contents($script, '<?php require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).';'
            .'(new Ryra\Core\Database\Query\Builder(new Ryra\Core\Database\Connection(["driver" => "sqlite", "name" => "x"])))'
            .'->from("t")->where("a", 5)->dd(); echo "NOT REACHED";');

        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>&1', $output, $code);
        unlink($script);

        $text = implode("\n", $output);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('select * from "t" where "a" = ?', $text);
        $this->assertStringContainsString('int(5)', $text);
        $this->assertStringNotContainsString('NOT REACHED', $text);
    }
}

#[Table('edge_owners')]
class EdgeOwner extends Model
{
    public static int $calls = 0;

    public function pets(): HasMany
    {
        return $this->hasMany(EdgePet::class, 'owner_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(EdgeTag::class, 'edge_owner_tag', 'owner_id', 'tag_id')->withPivot('note');
    }

    /** A relation over a plain table query (no model to resolve). */
    public function tablePets(): HasMany
    {
        return new HasMany(DB::table('edge_pets'), $this, 'edge_pets.owner_id', 'id');
    }

    protected function hiddenRelation(): HasMany
    {
        self::$calls++;

        return $this->pets();
    }

    public static function staticRelation(): void
    {
        self::$calls++;
    }

    public function relationWithArgument(int $x): HasMany
    {
        self::$calls++;

        return $this->pets();
    }
}

#[Table('edge_pets')]
class EdgePet extends Model
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(EdgeOwner::class, 'owner_id');
    }
}

#[Table('edge_tags')]
class EdgeTag extends Model
{
}

final class EdgeOwnerDto
{
    public int|string $id;

    public string $name;

    /** @var list<EdgePetDto> */
    public array $pets = [];

    /** @var list<EdgePetDto> */
    public array $tablePets = [];
}

final class EdgePetDto
{
    public int|string $id;

    public int|string|null $owner_id = null;

    public string $name;

    public ?EdgeOwnerDto $owner = null;
}

final class EdgePetNoKeyDto
{
    public int|string $id;

    public string $name;

    public ?EdgeOwnerDto $owner = null;
}

final class EdgeUntypedDto
{
    public $id;

    public $name;
}

final class EdgeWordNoIdDto
{
    public string $s;
}
