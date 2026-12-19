<?php

namespace Ryra\Core\ValidatedDTO\Tests;

use Ryra\Core\Database\DB;
use Ryra\Core\Database\Tests\DatabaseTestCase;
use Ryra\Core\Database\Tests\Fixtures\User;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Rules\Exists;
use Ryra\Core\ValidatedDTO\Rules\IsUnique;

class DatabaseRulesTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('users', ['id' => 'id', 'name' => 'string', 'email' => 'string', 'deleted_at' => 'datetime']);
        DB::table('users')->insert(['name' => 'Alice', 'email' => 'alice@example.com']);
    }

    public static function exceptAlice($query, mixed $value, array $values): void
    {
        $query->where('name', '!=', $values['name']);
    }

    private function check(Rule $rule, mixed $value, array $values = []): bool
    {
        $rule->setSchema(self::class);

        return $rule->check($value, $values, new Property('email'));
    }

    public function test_exists(): void
    {
        foreach (['users', User::class] as $source) {
            $this->assertTrue($this->check(new Exists($source), 1));
            $this->assertFalse($this->check(new Exists($source), 99));
            $this->assertTrue($this->check(new Exists($source, 'email'), 'alice@example.com'));
            $this->assertFalse($this->check(
                new Exists($source, 'email', where: 'exceptAlice'),
                'alice@example.com',
                ['name' => 'Alice']
            ));
        }
    }

    public function test_values_that_cannot_be_bound_never_reach_the_database(): void
    {
        foreach ([['x'], ['>', 0], true, new \stdClass()] as $value) {
            $this->assertFalse($this->check(new Exists('users'), $value));
            $this->assertFalse($this->check(new IsUnique('users'), $value));
        }
    }

    public function test_null_neither_exists_nor_is_taken(): void
    {
        DB::table('users')->insert(['name' => 'Bob', 'email' => null]);

        $this->assertFalse($this->check(new Exists('users', 'email'), null));
        $this->assertTrue($this->check(new IsUnique('users'), null));
    }

    public function test_isUnique(): void
    {
        foreach (['users', User::class] as $source) {
            $this->assertFalse($this->check(new IsUnique($source), 'alice@example.com'), 'field defaults to the property');
            $this->assertTrue($this->check(new IsUnique($source), 'bob@example.com'));
            $this->assertFalse($this->check(new IsUnique($source, 'name'), 'Alice'));
            $this->assertTrue($this->check(
                new IsUnique($source, where: 'exceptAlice'),
                'alice@example.com',
                ['name' => 'Alice']
            ));
        }
    }
}
