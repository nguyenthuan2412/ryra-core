<?php

namespace Ryra\Core\Support\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Support\Pluralizer;

class PluralizerTest extends TestCase
{
    protected function tearDown(): void
    {
        Pluralizer::useLanguage('english');
    }

    public function test_another_language(): void
    {
        $this->assertSame('horses', Pluralizer::plural('horse'));
        Pluralizer::useLanguage('french');
        $this->assertSame('chevaux', Pluralizer::plural('cheval'));
        $this->assertSame('cheval', Pluralizer::singular('chevaux'));
    }

    public function test_the_inflector_is_built_once_per_language(): void
    {
        $inflector = Pluralizer::inflector();

        $this->assertSame($inflector, Pluralizer::inflector());
        Pluralizer::useLanguage('english');
        $this->assertNotSame($inflector, Pluralizer::inflector());
    }
}
