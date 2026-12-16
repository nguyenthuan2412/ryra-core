<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use AsyncMongo\BSON\ObjectId;
use DateTimeImmutable;
use Ryra\Core\Database\Paginator;
use Ryra\Core\MongoDB\Collection;
use Ryra\Core\MongoDB\DB;
use Ryra\Core\MongoDB\Tests\Fixtures\User;
use Ryra\Core\MongoDB\Validation\ValidationException;

class QueryBuilderTest extends MongoTestCase
{
    /**
     * @return array<string, User>
     */
    private function seedUsers(): array
    {
        $alice = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'age' => 30,
            'role' => 'admin',
            'tags' => ['php', 'mongo'],
            'address' => ['city' => 'Hanoi', 'zip' => '10000'],
            'meta' => ['score' => 9.5],
        ]);

        $bob = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'age' => 20,
            'role' => 'user',
            'tags' => ['js'],
            'address' => ['city' => 'HCM', 'zip' => '70000'],
            'meta' => ['score' => 7.0],
        ]);

        $carol = User::create([
            'name' => 'Carol',
            'email' => 'carol@example.com',
            'age' => 40,
            'role' => 'admin',
            'active' => false,
            'tags' => ['php'],
            'address' => ['city' => 'Hanoi', 'zip' => '10001'],
            'meta' => ['score' => 5.0],
        ]);

        $dave = User::create([
            'name' => 'Dave',
            'email' => 'dave@example.com',
            'age' => 25,
            'role' => 'user',
            'tags' => [],
            'meta' => ['score' => 0],
        ]);

        return compact('alice', 'bob', 'carol', 'dave');
    }

    public function test_where_operators_exist_null_between_like_and_regex(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $this->assertSame(
            ['Alice', 'Carol'],
            User::query()->where('age', '>=', 30)->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame('Alice', User::query()->where('age', 30)->value('name'));

        $this->assertSame(
            ['Alice', 'Bob'],
            User::query()->whereIn('name', ['Alice', 'Bob'])->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Bob', 'Dave'],
            User::query()->whereNotIn('role', ['admin'])->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Dave'],
            User::query()->whereNull('address')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Carol'],
            User::query()->whereNotNull('address.city')->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Dave'],
            User::query()->whereBetween('age', [20, 30])->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Carol'],
            User::query()->whereNotBetween('age', [20, 30])->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice'],
            User::query()->whereLike('name', 'A%')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Bob', 'Carol', 'Dave'],
            User::query()->whereNotLike('name', 'A%')->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Bob'],
            User::query()->whereRegex('email', '^bob@')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Dave'],
            User::query()->whereExists('address', false)->pluck('name')->all(),
        );
    }

    public function test_grouping_and_or_where_semantics(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $this->assertSame(
            ['Alice'],
            User::query()->where('role', 'admin')->where('age', '<', 35)->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Carol'],
            User::query()->where('role', 'admin')->orWhere('age', 20)->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob'],
            User::query()
                ->where(static fn ($query) => $query->where('role', 'admin')->orWhere('age', 20))
                ->where('active', true)
                ->orderBy('name')
                ->pluck('name')->all(),
        );

        $this->assertSame(1, User::query()->where(['role' => 'admin', 'age' => 40])->count());

        $this->assertSame(
            ['Alice', 'Bob'],
            User::query()
                ->where('age', '>=', 30)
                ->where('active', true)
                ->orWhere('email', 'bob@example.com')
                ->orderBy('name')
                ->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Carol'],
            User::query()
                ->where('role', 'admin')
                ->orWhere('age', 20)
                ->where('active', true)
                ->orderBy('name')
                ->pluck('name')->all(),
        );
    }

    public function test_projection_ordering_limit_skip_and_pagination(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $rows = User::query()->select('name', 'age')->orderBy('age', 'desc')->limit(2)->get();
        $this->assertInstanceOf(Collection::class, $rows);
        $this->assertCount(2, $rows);
        $this->assertSame('Carol', $rows->first()->getAttribute('name'));
        $this->assertSame(40, $rows->first()->getAttribute('age'));
        $this->assertNull($rows->first()->getAttribute('email'));

        $alice = User::query()->exclude('email')->where('name', 'Alice')->first();
        $array = $alice->toArray();
        $this->assertArrayNotHasKey('email', $array);
        $this->assertArrayHasKey('name', $array);

        $this->assertSame(
            ['Carol', 'Alice', 'Dave', 'Bob'],
            User::query()->orderByDesc('age')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Dave', 'Alice'],
            User::query()->orderBy('age')->skip(1)->limit(2)->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Carol'],
            User::query()->orderBy('age')->forPage(2, 2)->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice' => 'alice@example.com', 'Bob' => 'bob@example.com', 'Carol' => 'carol@example.com', 'Dave' => 'dave@example.com'],
            User::query()->orderBy('name')->pluck('email', 'name')->all(),
        );

        $this->assertSame(4, User::query()->count());
        $this->assertTrue(User::query()->where('name', 'Alice')->exists());
        $this->assertTrue(User::query()->where('name', 'Nobody')->doesntExist());

        $paginator = User::query()->orderBy('age')->paginate(2, 1);
        $this->assertInstanceOf(Paginator::class, $paginator);
        $this->assertSame(4, $paginator->total);
        $this->assertSame(2, $paginator->perPage);
        $this->assertSame(1, $paginator->currentPage);
        $this->assertSame(2, $paginator->lastPage());
        $this->assertCount(2, $paginator->items);
        $this->assertTrue($paginator->hasMorePages());
        $this->assertSame('Bob', $paginator->items->first()->getAttribute('name'));

        $secondPage = User::query()->orderBy('age')->paginate(2, 2);
        $this->assertCount(2, $secondPage->items);
        $this->assertFalse($secondPage->hasMorePages());
        $this->assertSame('Alice', $secondPage->items->first()->getAttribute('name'));
        $this->assertArrayHasKey('data', $paginator->toArray());
    }

    public function test_cursor_chunk_and_each(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $names = [];

        foreach (User::query()->orderBy('name')->cursor() as $user) {
            $names[] = $user->getAttribute('name');
        }

        $this->assertSame(['Alice', 'Bob', 'Carol', 'Dave'], $names);

        $pages = [];
        User::query()->orderBy('age')->chunk(2, static function (Collection $results, int $page) use (&$pages): void {
            $pages[$page] = $results->count();
        });
        $this->assertSame([1 => 2, 2 => 2], $pages);

        $stopped = [];
        $result = User::query()->orderBy('age')->chunk(2, static function (Collection $results, int $page) use (&$stopped): bool {
            $stopped[$page] = $results->count();

            return false;
        });
        $this->assertFalse($result);
        $this->assertSame([1 => 2], $stopped);

        $visited = [];
        User::query()->orderBy('name')->each(static function (User $user) use (&$visited): void {
            $visited[] = $user->getAttribute('name');
        }, 2);
        $this->assertSame(['Alice', 'Bob', 'Carol', 'Dave'], $visited);
    }

    public function test_aggregate_and_distinct(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $roles = User::query()->distinct('role');
        sort($roles);
        $this->assertSame(['admin', 'user'], $roles);

        $result = User::query()->aggregate([
            ['$match' => ['role' => 'admin']],
            ['$group' => ['_id' => '$role', 'total' => ['$sum' => 1]]],
        ]);

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertCount(1, $result);
        $row = $result->first();
        $this->assertSame('admin', $row['_id']);
        $this->assertSame(2, $row['total']);
    }

    public function test_insert_update_increment_delete_and_raw_builder(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $this->assertSame(1, User::query()->insert([
            'name' => 'Eve',
            'email' => 'eve@example.com',
            'age' => '22',
        ]));
        $this->assertCount(5, $this->docs('users'));

        $eve = User::query()->where('email', 'eve@example.com')->first();
        $this->assertSame(22, $eve->getAttribute('age'));
        $this->assertTrue($eve->getAttribute('active'));
        $this->assertSame('user', $eve->getAttribute('role'));

        $this->assertSame(2, User::query()->insert([
            ['name' => 'Frank', 'email' => 'frank@example.com', 'age' => 28],
            ['name' => 'Grace', 'email' => 'grace@example.com', 'age' => 35],
        ]));
        $this->assertCount(7, $this->docs('users'));

        try {
            User::query()->insert([
                ['name' => 'Valid', 'email' => 'valid@example.com', 'age' => 20],
                ['name' => 'Invalid'],
            ]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertCount(7, $this->docs('users'));

        $this->assertSame(1, User::query()->where('email', 'eve@example.com')->update(['$set' => ['age' => '23']]));
        $this->assertSame(23, User::query()->where('email', 'eve@example.com')->value('age'));

        $this->assertSame(1, User::query()->where('email', 'eve@example.com')->increment('age', 2));
        $this->assertSame(25, User::query()->where('email', 'eve@example.com')->value('age'));

        $this->assertSame(1, User::query()->where('email', 'eve@example.com')->decrement('age', 1));
        $this->assertSame(24, User::query()->where('email', 'eve@example.com')->value('age'));

        $this->assertSame(1, User::query()->where('email', 'eve@example.com')->updateOne(['$set' => ['name' => 'Eve Updated']]));
        $this->assertSame('Eve Updated', User::query()->where('email', 'eve@example.com')->value('name'));

        $this->assertSame(1, User::query()->where('name', 'Eve Updated')->delete());
        $this->assertNull(User::query()->where('email', 'eve@example.com')->first());

        $raw = DB::collection('raw_docs');
        $this->assertSame(1, $raw->insert(['name' => 'raw1', 'value' => 'x']));
        $this->assertSame('x', DB::collection('raw_docs')->where('name', 'raw1')->value('value'));
        $this->assertSame(1, DB::collection('raw_docs')->where('name', 'raw1')->update(['$set' => ['value' => 'y']]));
        $this->assertSame('y', DB::collection('raw_docs')->where('name', 'raw1')->value('value'));
        $this->assertSame(1, DB::collection('raw_docs')->where('name', 'raw1')->deleteOne());
        $this->assertSame(0, DB::collection('raw_docs')->count());
    }

    public function test_query_casting_and_array_queries(): void
    {
        $this->requireMongo();
        $users = $this->seedUsers();

        $found = User::query()->where('_id', (string) $users['alice']->getKey())->first();
        $this->assertInstanceOf(User::class, $found);
        $this->assertSame('Alice', $found->getAttribute('name'));

        $this->assertSame(
            ['Alice', 'Bob'],
            User::query()->where('meta.score', '>=', 7)->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Carol'],
            User::query()->where('tags', 'php')->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice'],
            User::query()->whereAll('tags', ['php', 'mongo'])->pluck('name')->all(),
        );

        $this->assertSame(
            ['Bob', 'Carol'],
            User::query()->whereSize('tags', 1)->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Carol', 'Dave'],
            User::query()->where('created_at', '>=', '2020-01-01')->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Carol', 'Dave'],
            User::query()->whereRaw(['role' => 'admin'])->orWhereRaw(['role' => 'user'])->orderBy('name')->pluck('name')->all(),
        );

        $this->assertSame(
            ['Alice', 'Bob', 'Carol', 'Dave'],
            User::query()->where('created_at', '<=', new DateTimeImmutable())->orderBy('name')->pluck('name')->all(),
        );

        $raw = DB::collection('raw_arrays');
        $raw->insert(['name' => 'r1', 'items' => [['qty' => 1], ['qty' => 3]]]);
        $raw->insert(['name' => 'r2', 'items' => [['qty' => 0]]]);
        $this->assertSame('r1', DB::collection('raw_arrays')->whereElemMatch('items', ['qty' => ['$gt' => 2]])->value('name'));
    }
}
