<?php

namespace Ryra\Core\Support\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Support\Conditionable;

/** Support\Conditionable: the older twin of Support\Traits\Conditionable, not used by the framework itself. */
class ConditionableTest extends TestCase
{
    public function test_when_and_unless(): void
    {
        $object = new class {
            use Conditionable;
        };
        $yes = static fn (object $self, mixed $value): array => ['yes', $value];
        $no = static fn (object $self, mixed $value): array => ['no', $value];

        $this->assertSame(['yes', 5], $object->when(5, $yes, $no));
        $this->assertSame(['no', 0], $object->when(0, $yes, $no));
        $this->assertSame($object, $object->when(0, $yes));
        $this->assertSame($object, $object->when(5, static fn () => null));
        $this->assertSame(0, $object->when(5, static fn (): int => 0));
        $this->assertSame(['yes', true], $object->unless(0, $yes, $no));
        $this->assertSame(['no', false], $object->unless(5, $yes, $no));
    }
}
