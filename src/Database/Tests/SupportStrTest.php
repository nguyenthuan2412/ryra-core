<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Support\Str;

class SupportStrTest extends TestCase
{
    public function test_snake(): void
    {
        $this->assertSame('user_profile', Str::snake('UserProfile'));
        $this->assertSame('user_profile', Str::snake('userProfile'));
        $this->assertSame('api_response', Str::snake('APIResponse'));
    }

    public function test_studly_and_camel(): void
    {
        $this->assertSame('UserProfile', Str::studly('user_profile'));
        $this->assertSame('UserProfile', Str::studly('user-profile'));
        $this->assertSame('userProfile', Str::camel('user_profile'));
    }

    public function test_plural(): void
    {
        $this->assertSame('users', Str::plural('user'));
        $this->assertSame('boxes', Str::plural('box'));
        $this->assertSame('categories', Str::plural('category'));
        $this->assertSame('knives', Str::plural('knife'));
        $this->assertSame('leaves', Str::plural('leaf'));
    }

    public function test_tableize(): void
    {
        $this->assertSame('user_profiles', Str::tableize('App\\Models\\UserProfile'));
        $this->assertSame('categories', Str::tableize('Category'));
    }

    public function test_class_basename_and_unqualify(): void
    {
        $this->assertSame('UserProfile', Str::classBasename('App\\Models\\UserProfile'));
        $this->assertSame('UserProfile', Str::classBasename('UserProfile'));
        $this->assertSame('id', Str::unqualify('users.id'));
        $this->assertSame('id', Str::unqualify('id'));
    }
}
