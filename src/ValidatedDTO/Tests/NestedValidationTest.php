<?php

namespace Ryra\Core\ValidatedDTO\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Http\Request;
use Ryra\Core\ValidatedDTO\ValidatedDTO;
use Ryra\Core\ValidatedDTO\ValidationException;
use Ryra\Core\ValidatedDTO\Rules\IsInteger;
use Ryra\Core\ValidatedDTO\Rules\IsList;
use Ryra\Core\ValidatedDTO\Rules\IsMap;
use Ryra\Core\ValidatedDTO\Rules\IsOptional;
use Ryra\Core\ValidatedDTO\Rules\IsRequired;
use Ryra\Core\ValidatedDTO\Rules\IsRequiredWhen;
use Ryra\Core\ValidatedDTO\Rules\IsEmail;
use Ryra\Core\ValidatedDTO\Rules\IsEnum;
use Ryra\Core\ValidatedDTO\Rules\IsString;
use Ryra\Core\ValidatedDTO\Rules\Min;
use Ryra\Core\ValidatedDTO\Rules\Transform;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Property;

enum NestedType: string
{
    case Admin = 'admin';
    case User = 'user';
}

class NestedLineDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsString]
    public mixed $name = null;

    #[IsOptional]
    #[IsInteger(transform: true)]
    public mixed $quantity = null;
}

class NestedOrderDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsInteger(transform: true)]
    public mixed $name = null;

    #[IsOptional]
    #[IsMap(NestedLineDTO::class)]
    public mixed $main = null;

    #[IsOptional]
    #[IsList(NestedLineDTO::class)]
    public mixed $lines = null;
}

class NestedTreeDTO extends ValidatedDTO
{
    #[IsRequired]
    public mixed $label = null;

    #[IsOptional]
    #[IsList(NestedTreeDTO::class)]
    public mixed $children = null;

    #[IsOptional]
    #[IsMap(NestedTreeDTO::class)]
    public mixed $next = null;
}

class NestedDependentDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsEnum(NestedType::class, transform: true)]
    public mixed $type = null;

    #[IsRequiredWhen('type', ['admin'])]
    public mixed $reason = null;
}

class NestedContactDTO extends ValidatedDTO
{
    #[IsRequired]
    public mixed $method = null;

    #[IsRequiredWhen('method', ['email'])]
    #[IsEmail]
    public mixed $email = null;

    #[IsOptional]
    #[IsRequiredWhen('method', ['phone'])]
    #[IsString]
    public mixed $phone = null;
}

class NestedTransformDTO extends ValidatedDTO
{
    #[Transform('trim')]
    #[Transform('upper')]
    #[Min(3)]
    public mixed $code = null;

    public static function trim(mixed $value): string
    {
        return \trim((string) $value);
    }

    public static function upper(mixed $value): string
    {
        return \strtoupper($value);
    }
}

class NestedOptionalDTO extends ValidatedDTO
{
    #[IsOptional]
    public mixed $note = null;
}

class NestedShapeDTO extends ValidatedDTO
{
    #[IsOptional]
    #[IsMap(NestedOptionalDTO::class)]
    public mixed $map = null;

    #[IsOptional]
    #[IsList(NestedOptionalDTO::class)]
    public mixed $list = null;
}

class NestedValidationTest extends TestCase
{
    private function errorsOf(callable $callback): array
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            return $e->getErrors();
        }

        $this->fail('Expected ValidationException');
    }

    public function test_errors_of_parent_and_nested_dto_do_not_overwrite_each_other(): void
    {
        $errors = $this->errorsOf(fn() => NestedOrderDTO::fromArray([
            'name' => 'abc',
            'main' => ['name' => 5],
        ], validate: true));

        $this->assertSame([
            'name'      => ['The name must be integer'],
            'main.name' => ['The name must be string'],
        ], $errors);
    }

    public function test_errors_of_every_list_item_are_reported(): void
    {
        $errors = $this->errorsOf(fn() => NestedOrderDTO::fromArray([
            'name'  => 1,
            'lines' => [['name' => null], ['name' => 'ok'], ['name' => 5, 'quantity' => 'x']],
        ], validate: true));

        $this->assertSame(['lines.0.name', 'lines.2.name', 'lines.2.quantity'], \array_keys($errors));
    }

    public function test_invalid_map_or_list_only_reports_itself(): void
    {
        $errors = $this->errorsOf(fn() => NestedOrderDTO::fromArray([
            'name'  => 1,
            'main'  => 'text',
            'lines' => 'text',
        ], validate: true));

        $this->assertSame(['main', 'lines'], \array_keys($errors));
    }

    public function test_dto_can_reference_itself(): void
    {
        $tree = NestedTreeDTO::fromArray([
            'label'    => 'root',
            'children' => [['label' => 'a', 'children' => [['label' => 'b']]]],
            'next'     => ['label' => 'c'],
        ], validate: true);

        $this->assertSame('b', $tree->children[0]->children[0]->label);
        $this->assertSame('c', $tree->next->label);

        $errors = $this->errorsOf(fn() => NestedTreeDTO::fromArray([
            'label'    => 'root',
            'children' => [['label' => 'a', 'children' => [['label' => null]]]],
        ], validate: true));

        $this->assertSame(['children.0.children.0.label'], \array_keys($errors));
    }

    public function test_transformed_values_are_written_to_the_dto_and_its_nested_dtos(): void
    {
        $order = NestedOrderDTO::fromArray([
            'name'  => '1',
            'main'  => ['name' => 'a', 'quantity' => '2'],
            'lines' => [['name' => 'b', 'quantity' => '3']],
        ], validate: true);

        $this->assertSame(1, $order->name);
        $this->assertSame(2, $order->main->quantity);
        $this->assertSame(3, $order->lines[0]->quantity);
    }

    public function test_values_are_not_transformed_without_validation(): void
    {
        $this->assertSame('1', NestedOrderDTO::fromArray(['name' => '1'])->name);
    }

    public function test_other_fields_compare_against_the_raw_value(): void
    {
        $errors = $this->errorsOf(fn() => NestedDependentDTO::fromArray(['type' => 'admin'], validate: true));
        $this->assertSame(['reason'], \array_keys($errors));

        $dto = NestedDependentDTO::fromArray(['type' => 'user'], validate: true);
        $this->assertSame(NestedType::User, $dto->type);
    }

    public function test_fromJson_rejects_json_that_is_not_an_object(): void
    {
        foreach (['5', 'null', '"text"', 'true'] as $json) {
            try {
                NestedLineDTO::fromJson($json);
                $this->fail("Expected InvalidArgumentException for $json");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('JSON string is invalid', $e->getMessage());
            }
        }
    }

    public function test_failedValidation_returns_json_without_session_and_accept_header(): void
    {
        $exception = new ValidationException('Invalid', NestedLineDTO::class, ['main.name' => ['required']]);

        $response = NestedLineDTO::failedValidation(new Request(), $exception);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            ['message' => 'Invalid', 'errors' => ['main.name' => ['required']]],
            \json_decode($response->getContent(), true)
        );
    }

    public function test_isRequiredWhen_skips_the_other_rules_of_a_null_value(): void
    {
        $this->assertNull(NestedContactDTO::fromArray(['method' => 'post'], validate: true)->email);

        $errors = $this->errorsOf(fn() => NestedContactDTO::fromArray(['method' => 'post', 'email' => 'x'], validate: true));
        $this->assertSame(['email'], \array_keys($errors), 'a given value is still validated');

        $errors = $this->errorsOf(fn() => NestedContactDTO::fromArray(['method' => 'email'], validate: true));
        $this->assertContains('The email is required', $errors['email']);
    }

    public function test_isRequiredWhen_wins_over_isOptional(): void
    {
        $errors = $this->errorsOf(fn() => NestedContactDTO::fromArray(['method' => 'phone'], validate: true));

        $this->assertContains('The phone is required', $errors['phone']);
    }

    public function test_transform_can_be_repeated(): void
    {
        $this->assertSame('ABC', NestedTransformDTO::fromArray(['code' => ' abc '], validate: true)->code);
        $this->assertSame(['code'], \array_keys(
            $this->errorsOf(fn() => NestedTransformDTO::fromArray(['code' => ' ab '], validate: true))
        ));
    }

    public function test_values_with_the_wrong_shape_are_not_turned_into_empty_dtos(): void
    {
        $errors = $this->errorsOf(fn() => NestedShapeDTO::fromArray([
            'map'  => [1, 2],
            'list' => ['text', ['note' => 'ok'], [1], null, []],
        ], validate: true));

        $this->assertSame(['map', 'list.0', 'list.2', 'list.3'], \array_keys($errors));
    }

    public function test_existing_nested_dtos_are_kept(): void
    {
        $item = NestedOptionalDTO::fromArray(['note' => 'a']);
        $dto = NestedShapeDTO::fromArray(['map' => $item, 'list' => [$item]], validate: true);

        $this->assertSame($item, $dto->map);
        $this->assertSame($item, $dto->list[0]);
    }

    public function test_a_dto_that_cannot_be_compiled_never_skips_the_validation(): void
    {
        $class = new class extends ValidatedDTO {
            #[IsEnum('NotAnEnum')]
            public mixed $type = null;

            public function __construct(array $fields = [], bool $validate = false)
            {
                if ($validate) {
                    parent::__construct($fields, true);
                }
            }
        };

        foreach ([1, 2] as $_) {
            try {
                new $class(['type' => 'x'], true);
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Enum class not exists.', $e->getMessage());
            }
        }
    }

    public function test_setRules_replaces_the_previous_rules(): void
    {
        $property = new Property('f', [new IsOptional(), new IsString()]);
        $this->assertTrue($property->hasNullable());

        $property->setRules([new IsInteger()]);
        $this->assertFalse($property->hasNullable());
        $this->assertFalse($property->hasRule(IsString::class));
        $this->assertContainsOnlyInstancesOf(Rule::class, $property->getRules());
    }
}
