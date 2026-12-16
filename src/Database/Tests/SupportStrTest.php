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

    public function test_extends_support_str(): void
    {
        $this->assertInstanceOf(\Ryra\Core\Support\Str::class, new Str());
        $this->assertSame('xin-chao-orm', Str::slug('Xin Chào ORM'));
        $this->assertTrue(Str::startsWith('user_profile', 'user'));
    }

    public function test_snake_keeps_acronyms_together_and_supports_delimiter(): void
    {
        $this->assertSame('user_id', Str::snake('userID'));
        $this->assertSame('sms_log', Str::snake('SMSLog'));
        $this->assertSame('html-parser', Str::snake('HTMLParser', '-'));
        // Inherited helpers built on snake() use the ORM rules too.
        $this->assertSame('api-response', Str::kebab('APIResponse'));
    }

    public function test_plural_count_and_table_names_are_stable(): void
    {
        $this->assertSame('user', Str::plural('user', 1));
        $this->assertSame('users', Str::plural('user', [1, 2]));
        $this->assertSame('sms_logs', Str::tableize('App\\Models\\SMSLog'));
        $this->assertSame('statuses', Str::tableize('Status'));
    }

    public function test_class_basename_and_unqualify(): void
    {
        $this->assertSame('UserProfile', Str::classBasename('App\\Models\\UserProfile'));
        $this->assertSame('UserProfile', Str::classBasename('UserProfile'));
        $this->assertSame('id', Str::unqualify('users.id'));
        $this->assertSame('id', Str::unqualify('id'));
    }
}
