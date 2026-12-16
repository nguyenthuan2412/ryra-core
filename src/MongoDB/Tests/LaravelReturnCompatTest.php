<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use Ryra\Core\Collection\Collection as BaseCollection;
use Ryra\Core\Collection\LazyCollection;
use Ryra\Core\MongoDB\Tests\Fixtures\User;

/**
 * Return values / scoping that must match Laravel.
 */
class LaravelReturnCompatTest extends MongoTestCase
{
    private function seedUsers(): void
    {
        foreach (['Alice' => 30, 'Bob' => 40, 'Carol' => 50] as $name => $age) {
            User::create(['name' => $name, 'email' => strtolower($name).'@example.com', 'age' => $age]);
        }
    }

    /** @return array<string, int> */
    private function ages(): array
    {
        $ages = [];

        foreach ($this->docs('users') as $doc) {
            $ages[$doc['name']] = $doc['age'];
        }

        ksort($ages);

        return $ages;
    }

    public function test_model_update_changes_only_that_document_and_returns_bool(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $bob = User::query()->where('name', 'Bob')->first();

        $this->assertTrue($bob->update(['age' => 41]));
        $this->assertSame(41, $bob->getAttribute('age'));
        $this->assertSame(['Alice' => 30, 'Bob' => 41, 'Carol' => 50], $this->ages());
        $this->assertFalse((new User())->update(['age' => 1]));
        $this->assertSame(['Alice' => 30, 'Bob' => 41, 'Carol' => 50], $this->ages());
    }

    public function test_model_increment_and_decrement_change_only_that_document(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $alice = User::query()->where('name', 'Alice')->first();

        $this->assertSame(1, $alice->increment('age', 5));
        $this->assertSame(1, $alice->decrement('age'));
        $this->assertSame(34, $alice->getAttribute('age'));
        $this->assertSame(['Alice' => 34, 'Bob' => 40, 'Carol' => 50], $this->ages());
    }

    public function test_static_increment_runs_against_the_query_like_laravel(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $this->assertSame(3, User::increment('age'));
        $this->assertSame(1, User::query()->where('name', 'Carol')->decrement('age', 11));
        $this->assertSame(['Alice' => 31, 'Bob' => 41, 'Carol' => 40], $this->ages());
    }

    public function test_pluck_returns_collection(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $names = User::query()->orderBy('name')->pluck('name');

        $this->assertInstanceOf(BaseCollection::class, $names);
        $this->assertSame(['Alice', 'Bob', 'Carol'], $names->all());
        $this->assertSame(
            ['Alice' => 30, 'Bob' => 40, 'Carol' => 50],
            User::query()->orderBy('name')->pluck('age', 'name')->all(),
        );
        $this->assertSame(2, User::query()->whereIn('name', $names->take(2))->count());
    }

    public function test_cursor_returns_lazy_collection(): void
    {
        $this->requireMongo();
        $this->seedUsers();

        $cursor = User::query()->orderBy('name')->cursor();

        $this->assertInstanceOf(LazyCollection::class, $cursor);
        $this->assertSame(
            ['Alice', 'Bob', 'Carol'],
            $cursor->map(fn (User $u) => $u->getAttribute('name'))->values()->all(),
        );
        $this->assertCount(3, iterator_to_array($cursor));
    }
}
