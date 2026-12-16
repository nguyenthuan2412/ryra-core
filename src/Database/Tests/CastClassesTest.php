<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Casts\AsArray;
use Ryra\Core\Database\Casts\AsBoolean;
use Ryra\Core\Database\Casts\AsDateTime;
use Ryra\Core\Database\Casts\AsFloat;
use Ryra\Core\Database\Casts\AsInteger;
use Ryra\Core\Database\Casts\AsObject;
use Ryra\Core\Database\Casts\AsString;
use Ryra\Core\Database\Casts\CastsAttributes;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Tests\Fixtures\Status;

class CastClassesTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        DB::statement(
            'CREATE TABLE cast_items (id INTEGER PRIMARY KEY AUTOINCREMENT, code INTEGER, price TEXT, qty TEXT, '
            .'active INTEGER, settings TEXT, meta TEXT, published_at TEXT, status TEXT, slug TEXT)'
        );
    }

    public function test_every_built_in_cast_implements_casts_attributes(): void
    {
        foreach ([AsInteger::class, AsFloat::class, AsString::class, AsBoolean::class,
            AsArray::class, AsObject::class, AsDateTime::class] as $class) {
            $this->assertTrue(is_subclass_of($class, CastsAttributes::class), $class);
        }
    }

    public function test_values_are_cast_when_read_and_converted_when_stored(): void
    {
        $item = new CastItem();
        $item->forceFill([
            'code' => 42,
            'price' => '9.5',
            'qty' => '7',
            'active' => true,
            'settings' => ['a' => 1, 'ü' => 'é'],
            'meta' => ['x' => 'y'],
            'published_at' => new DateTimeImmutable('2026-12-16 10:30:00'),
            'status' => Status::Published,
            'slug' => 'Hello',
        ]);

        // Storage form.
        $stored = $item->getAttributes();
        $this->assertSame(1, $stored['active']);
        $this->assertSame('{"a":1,"ü":"é"}', $stored['settings']);
        $this->assertSame('{"x":"y"}', $stored['meta']);
        $this->assertSame('2026-12-16 10:30:00', $stored['published_at']);
        $this->assertSame(Status::Published->value, $stored['status']);
        $this->assertSame('stored:Hello', $stored['slug']);

        $item->save();
        $fresh = CastItem::query()->find($item->getKey());

        $this->assertSame('42', $fresh->code);
        $this->assertSame(9.5, $fresh->price);
        $this->assertSame(7, $fresh->qty);
        $this->assertTrue($fresh->active);
        $this->assertSame(['a' => 1, 'ü' => 'é'], $fresh->settings);
        $this->assertEquals((object) ['x' => 'y'], $fresh->meta);
        $this->assertEquals(new DateTimeImmutable('2026-12-16 10:30:00'), $fresh->published_at);
        $this->assertSame(Status::Published, $fresh->status);
        $this->assertSame('Hello', $fresh->slug);
    }

    public function test_null_values_are_not_cast(): void
    {
        $id = DB::table('cast_items')->insertGetId(['code' => null]);
        $item = CastItem::query()->find($id);

        $this->assertInstanceOf(CastItem::class, $item);

        $this->assertNull($item->code);
        $this->assertNull($item->settings);
        $this->assertNull($item->published_at);
    }

    public function test_to_array_uses_cast_classes(): void
    {
        $item = new CastItem();
        $item->forceFill(['qty' => '3', 'active' => 0, 'settings' => '{"k":true}']);

        $array = $item->toArray();

        $this->assertSame(3, $array['qty']);
        $this->assertFalse($array['active']);
        $this->assertSame(['k' => true], $array['settings']);
    }

    /**
     * @return iterable<string, array{0: class-string<Model>, 1: string, 2: string}>
     */
    public static function legacyCasts(): iterable
    {
        yield 'int' => [LegacyIntCastModel::class, 'int', 'AsInteger'];
        yield 'string' => [LegacyStringCastModel::class, 'string', 'AsString'];
        yield 'json' => [LegacyJsonCastModel::class, 'json', 'AsArray'];
        yield 'datetime' => [LegacyDatetimeCastModel::class, 'datetime', 'AsDateTime'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyCasts')]
    public function test_legacy_string_casts_are_rejected_with_a_hint(string $model, string $legacy, string $suggested): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid cast '{$legacy}' for {$model}::\$id. Use {$suggested}::class instead.");

        $model::metadata();
    }

    public function test_unknown_cast_class_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A cast must be a class implementing CastsAttributes (e.g. AsInteger::class) or an enum class.');

        UnknownCastModel::metadata();
    }
}

#[Table('cast_items')]
#[Casts([
    'code' => AsString::class,
    'price' => AsFloat::class,
    'qty' => AsInteger::class,
    'active' => AsBoolean::class,
    'settings' => AsArray::class,
    'meta' => AsObject::class,
    'published_at' => AsDateTime::class,
    'status' => Status::class,
    'slug' => \Ryra\Core\Database\Tests\Fixtures\CustomCast::class,
])]
class CastItem extends Model
{
}

#[Table('cast_items')]
#[Casts(['id' => 'int'])]
class LegacyIntCastModel extends Model
{
}

#[Table('cast_items')]
#[Casts(['id' => 'string'])]
class LegacyStringCastModel extends Model
{
}

#[Table('cast_items')]
#[Casts(['id' => 'json'])]
class LegacyJsonCastModel extends Model
{
}

#[Table('cast_items')]
#[Casts(['id' => 'datetime'])]
class LegacyDatetimeCastModel extends Model
{
}

#[Table('cast_items')]
#[Casts(['id' => \stdClass::class])]
class UnknownCastModel extends Model
{
}
