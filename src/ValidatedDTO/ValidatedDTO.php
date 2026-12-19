<?php

namespace Ryra\Core\ValidatedDTO;

use Ryra\Core\ValidatedDTO\ValidationException;
use Ryra\Core\ValidatedDTO\Rules\IsList;
use Ryra\Core\ValidatedDTO\Rules\IsMap;
use Ryra\Core\BaseDTO\BaseDTO;
use Ryra\Core\Http\Response;
use Ryra\Core\Http\Request;
use Ryra\Core\Support\Str;
use ReflectionAttribute;

class ValidatedDTO extends BaseDTO
{
    protected static array $schemas = [];

    public function __construct(array $fields, bool $validate = false)
    {
        if (!$this->has(static::class)) {
            $this->compile(static::class);
        }

        $this->hydrate($fields);

        if ($validate) {
            $this->validate();
        }
    }

    /**
     * Response of a failed validation. Override it to change the format, or to redirect back to a form.
     */
    public static function failedValidation(Request $request, ValidationException $th): Response
    {
        return Response::json([
            'message' => $th->getMessage(),
            'errors' => $th->getErrors()
        ])->setStatusCode($th->getStatusCode());
    }

    private function has(string $schema): bool
    {
        return isset(static::$schemas[$schema]);
    }

    private function hydrate(array $fields): void
    {
        /** @var Property[] */
        $schema = static::$schemas[static::class];
        foreach ($schema as $property) {
            $value = $fields[$property->name] ?? null;
            if ($value === null) {
                continue;
            }

            if (\is_array($value)) {
                $dtoClass = $property->mapRule?->dtoClass;
                $itemClass = $property->listRule?->ruleOrSchema;
                if (!empty($dtoClass) && ($value === [] || !\array_is_list($value))) {
                    $value = new $dtoClass($value);
                } else if (!empty($itemClass) && \is_a($itemClass, ValidatedDTO::class, true)) {
                    foreach ($value as $index => $item) {
                        if ($this->isMapValue($item)) {
                            $value[$index] = new $itemClass((array) $item);
                        }
                    }
                }
            }

            $this->{$property->name} = $value;
        }
    }

    /**
     * Whether the list item can be turned into a DTO. Other items are left as they are and fail the validation.
     */
    private function isMapValue(mixed $item): bool
    {
        return $item instanceof \stdClass || $item === [] || (\is_array($item) && !\array_is_list($item));
    }

    private function compile(string $schema): void
    {
        $properties = [];
        $nestedSchemas = [];
        $reflectionClass = new \ReflectionClass($schema);
        $reflectionProperties = $reflectionClass->getProperties();
        foreach ($reflectionProperties as $reflectionProperty) {
            if ($reflectionProperty->isStatic()) {
                continue;
            }

            $propertyName = $reflectionProperty->getName();

            $rules = $reflectionProperty->getAttributes(
                Rule::class,
                ReflectionAttribute::IS_INSTANCEOF
            );
            $property = new Property($propertyName);
            if (!empty($rules)) {
                foreach ($rules as $index => $rule) {
                    $rules[$index] = $rule->newInstance();
                    $rules[$index]->setSchema($schema);
                }

                $property->setRules($rules);

                $isMapRule = $property->getRule(IsMap::class);
                if ($isMapRule instanceof IsMap && !empty($isMapRule->dtoClass)) {
                    $nestedSchemas[] = $isMapRule->dtoClass;
                }

                $isListRule = $property->getRule(IsList::class);
                if (
                    $isListRule instanceof IsList
                    && !empty($isListRule->ruleOrSchema)
                    && \is_a($isListRule->ruleOrSchema, ValidatedDTO::class, true)
                ) {
                    $nestedSchemas[] = $isListRule->ruleOrSchema;
                }
            }
            $properties[] = $property;
        }

        // Register before compiling the nested DTOs, so a DTO can reference itself (e.g. a tree).
        static::$schemas[$schema] = $properties;
        foreach ($nestedSchemas as $nestedSchema) {
            if (!$this->has($nestedSchema)) {
                $this->compile($nestedSchema);
            }
        }
    }

    private function validate(): void
    {
        $values = $this->toArray();
        $errors = $this->handleValidate(static::class, $values, $values, $this);

        if (!empty($errors)) {
            throw new ValidationException('The given data was invalid.', static::class, $errors);
        }
    }

    /**
     * Validate the values against the schema.
     *
     * @param array $dtoValues Values of the root DTO
     * @param object|null $target DTO that receives the values changed by the rules (`Transform`, `transform: true`)
     * @param string $path Prefix of the error keys, e.g. `address.` or `items.1.`
     */
    private function handleValidate(
        string $schema,
        array $values,
        array &$dtoValues,
        ?object $target = null,
        string $path = ''
    ): array {
        $errors = [];
        foreach (static::$schemas[$schema] as $property) {
            $original = $value = $values[$property->name] ?? null;
            if ($value === null && $this->canBeNull($property, $values)) {
                continue;
            }

            $key = $path . $property->name;
            foreach ($property->getRules() as $rule) {
                if ($rule->check($value, $values, $property) === false) {
                    $errors[$key][] = $rule->message($value, $property->name);
                    if ($property->hasBail()) {
                        break;
                    }
                    continue;
                }

                if ($rule instanceof IsList && !empty($rule->ruleOrSchema)) {
                    $errors += $this->validateItems($rule->ruleOrSchema, $value, $dtoValues, $property, $key);
                } else if ($rule instanceof IsMap && !empty($rule->dtoClass)) {
                    $errors += $this->validateNested($rule->dtoClass, $value, $dtoValues, $key);
                }
            }

            // $values keeps the raw input on purpose: rules of other fields compare against it.
            if ($target !== null && $value !== $original) {
                $target->{$property->name} = $value;
            }
        }

        return $errors;
    }

    /**
     * Whether the other rules are skipped for a null value.
     */
    private function canBeNull(Property $property, array $values): bool
    {
        $requiredWhen = $property->requiredWhenRule;
        if ($requiredWhen === null) {
            return $property->hasNullable();
        }

        $value = null;

        return $requiredWhen->check($value, $values, $property);
    }

    private function validateItems(
        string $ruleOrSchema,
        array $items,
        array &$dtoValues,
        Property $property,
        string $key
    ): array {
        $errors = [];
        $isRule = \is_a($ruleOrSchema, Rule::class, true);
        foreach ($items as $index => $item) {
            if (!$isRule && !$item instanceof BaseDTO) {
                $errors["$key.$index"][] = (new IsMap)->message($item, "{$property->name}.$index");
                continue;
            }

            if (!$isRule) {
                $errors += $this->validateNested($ruleOrSchema, $item, $dtoValues, "$key.$index");
                continue;
            }

            $rule = new $ruleOrSchema;
            if ($rule->check($item, $dtoValues, $property) === false) {
                $errors["$key.$index"][] = $rule->message($item, "{$property->name}.$index");
            }
        }

        return $errors;
    }

    private function validateNested(string $schema, mixed $value, array &$dtoValues, string $key): array
    {
        $values = $value instanceof BaseDTO ? $value->toArray() : (array) $value;
        $target = $value instanceof $schema ? $value : null;

        return $this->handleValidate($schema, $values, $dtoValues, $target, "$key.");
    }

    public static function fromArray(array $fields, bool $validate = false): static
    {
        return new static($fields, $validate);
    }

    public static function fromJson(string $json, bool $validate = false): static
    {
        if (Str::isJson($json)) {
            $fields = \json_decode($json, true);
            if (\is_array($fields)) {
                return self::fromArray($fields, $validate);
            }
        }

        throw new \InvalidArgumentException('JSON string is invalid');
    }
}