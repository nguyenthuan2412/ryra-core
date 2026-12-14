<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Validation;

use DateTimeInterface;
use InvalidArgumentException;
use Ryra\Core\MongoDB\Metadata\Metadata;
use Ryra\Core\MongoDB\Schema\Schema;
use Ryra\Core\MongoDB\Support\Bson;
use Throwable;
use Traversable;

/**
 * Mongoose-like document and update validator.
 *
 * Validation runs before every insert and update. Nested objects, arrays of
 * objects, custom validators, defaults, strict mode and update operators are
 * supported, and failures are collected into a ValidationException.
 */
final class Validator
{
    /**
     * Validate a full document (or selected fields on an update).
     *
     * @param array<string, mixed> $document
     * @param list<string>|null $only top-level fields to validate; null validates every field
     *
     * @throws ValidationException
     */
    public static function validateDocument(array $document, Metadata $meta, ?array $only = null): void
    {
        $errors = [];
        $onlySet = $only === null ? null : array_fill_keys($only, true);

        foreach ($meta->schema as $field => $rule) {
            if ($onlySet !== null && !self::shouldValidateField($field, $onlySet)) {
                continue;
            }

            $required = (bool) ($rule['required'] ?? false);

            if (!array_key_exists($field, $document) || $document[$field] === null) {
                if ($required) {
                    $errors[$field][] = "The {$field} field is required.";
                }

                continue;
            }

            if ($required && is_string($document[$field]) && $document[$field] === '') {
                $errors[$field][] = "The {$field} field is required.";
                continue;
            }

            self::validateRule($field, $document[$field], $rule, $document, $errors);
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    /**
     * @param array<string, true> $onlySet
     */
    private static function shouldValidateField(string $field, array $onlySet): bool
    {
        if (isset($onlySet[$field])) {
            return true;
        }

        foreach ($onlySet as $only => $_) {
            if (str_starts_with($only, $field.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate and cast a value at a specific dotted path.
     *
     * @throws ValidationException
     */
    public static function validatePath(string $path, mixed $value, Metadata $meta, bool $requiredCheck = true): mixed
    {
        $rule = Schema::resolveRule($meta->schema, $path);

        if ($rule === null) {
            if ($meta->strict) {
                return $value;
            }

            return $value;
        }

        $cast = Schema::castValue($value, $rule);

        if ($requiredCheck && (bool) ($rule['required'] ?? false) && ($cast === null || $cast === '')) {
            throw new ValidationException([$path => ["The {$path} field is required."]], "Validation failed: {$path}: The {$path} field is required.");
        }

        $errors = [];

        if ($cast !== null) {
            self::validateRule($path, $cast, $rule, [], $errors);
        } elseif ((bool) ($rule['required'] ?? false)) {
            $errors[$path][] = "The {$path} field is required.";
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $cast;
    }

    /**
     * @param array<string, mixed> $root
     * @param array<string, list<string>> $errors
     */
    private static function validateRule(string $path, mixed $value, array $rule, array $root, array &$errors): void
    {
        $type = $rule['type'] ?? 'mixed';

        if (!self::matchesType($value, $type)) {
            $expected = is_array($type) ? implode('|', $type) : (string) $type;
            $errors[$path][] = "The {$path} field must be of type {$expected}.";

            return;
        }

        if ($value === null) {
            return;
        }

        $types = is_array($type) ? $type : [$type];

        foreach ($types as $singleType) {
            if ($singleType === 'object' && isset($rule['schema']) && is_array($rule['schema']) && is_array($value)) {
                foreach ($rule['schema'] as $field => $subRule) {
                    $subPath = $path.'.'.$field;
                    $required = (bool) ($subRule['required'] ?? false);

                    if (!array_key_exists($field, $value) || $value[$field] === null) {
                        if ($required) {
                            $errors[$subPath][] = "The {$subPath} field is required.";
                        }

                        continue;
                    }

                    self::validateRule($subPath, $value[$field], $subRule, $value, $errors);
                }
            }

            if ($singleType === 'array' && is_array($value)) {
                self::validateArrayRules($path, $value, $rule, $root, $errors);
            }
        }

        self::validateScalarRules($path, $value, $rule, $root, $errors);
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $root
     * @param array<string, list<string>> $errors
     */
    private static function validateArrayRules(string $path, array $value, array $rule, array $root, array &$errors): void
    {
        [$minItems, $minItemsMessage] = self::option($rule, 'minItems');
        [$maxItems, $maxItemsMessage] = self::option($rule, 'maxItems');

        $count = count($value);

        if ($minItems !== null && $count < $minItems) {
            $errors[$path][] = $minItemsMessage ?? "The {$path} field must contain at least {$minItems} items.";
        }

        if ($maxItems !== null && $count > $maxItems) {
            $errors[$path][] = $maxItemsMessage ?? "The {$path} field must contain at most {$maxItems} items.";
        }

        if (($rule['uniqueItems'] ?? false) === true) {
            $seen = [];

            foreach ($value as $item) {
                $key = self::stableKey($item);

                if (isset($seen[$key])) {
                    $errors[$path][] = "The {$path} field must contain unique items.";
                    break;
                }

                $seen[$key] = true;
            }
        }

        if (isset($rule['items']) && is_array($rule['items'])) {
            foreach ($value as $index => $item) {
                $itemPath = $path.'.'.$index;
                $required = (bool) ($rule['items']['required'] ?? false);

                if ($item === null) {
                    if ($required) {
                        $errors[$itemPath][] = "The {$itemPath} field is required.";
                    }

                    continue;
                }

                self::validateRule($itemPath, $item, $rule['items'], $root, $errors);
            }
        }
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $root
     * @param array<string, list<string>> $errors
     */
    private static function validateScalarRules(string $path, mixed $value, array $rule, array $root, array &$errors): void
    {
        [$min, $minMessage] = self::option($rule, 'min');
        [$max, $maxMessage] = self::option($rule, 'max');

        if ($min !== null && self::comparable($value) !== null && self::comparable($min) !== null) {
            if (self::comparable($value) < self::comparable($min)) {
                $errors[$path][] = $minMessage ?? "The {$path} field must be at least {$min}.";
            }
        }

        if ($max !== null && self::comparable($value) !== null && self::comparable($max) !== null) {
            if (self::comparable($value) > self::comparable($max)) {
                $errors[$path][] = $maxMessage ?? "The {$path} field must be at most {$max}.";
            }
        }

        if (is_string($value)) {
            [$minLength, $minLengthMessage] = self::option($rule, 'minLength');
            [$maxLength, $maxLengthMessage] = self::option($rule, 'maxLength');
            $length = mb_strlen($value);

            if ($minLength !== null && $length < $minLength) {
                $errors[$path][] = $minLengthMessage ?? "The {$path} field must be at least {$minLength} characters.";
            }

            if ($maxLength !== null && $length > $maxLength) {
                $errors[$path][] = $maxLengthMessage ?? "The {$path} field must not be greater than {$maxLength} characters.";
            }

            [$match, $matchMessage] = self::option($rule, 'match');
            $match ??= $rule['regex'] ?? null;

            if ($match !== null) {
                $matched = is_string($match)
                    ? self::matchesRegex($match, $value)
                    : (is_callable($match) ? (bool) $match($value) : false);

                if (!$matched) {
                    $errors[$path][] = $matchMessage ?? "The {$path} field does not match the required pattern.";
                }
            }
        }

        if (isset($rule['enum']) && is_array($rule['enum'])) {
            if (!in_array($value, $rule['enum'], true)) {
                $allowed = implode(', ', array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : get_debug_type($item), $rule['enum']));
                $errors[$path][] = "The {$path} field must be one of: {$allowed}.";
            }
        }

        $validator = $rule['validate'] ?? $rule['validator'] ?? null;

        if ($validator !== null) {
            $message = $rule['messages']['validate'] ?? "The {$path} field is invalid.";

            if (is_array($validator) && array_key_exists('validator', $validator)) {
                $message = $validator['message'] ?? $message;
                $validator = $validator['validator'];
            }

            if (is_callable($validator)) {
                try {
                    $result = $validator($value, $root, $path);
                } catch (Throwable $exception) {
                    $errors[$path][] = $exception->getMessage() !== '' ? $exception->getMessage() : $message;
                    $result = true;
                }

                if ($result === false) {
                    $errors[$path][] = $message;
                } elseif (is_string($result) && $result !== '') {
                    $errors[$path][] = $result;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $rule
     * @return array{0: mixed, 1: ?string}
     */
    private static function option(array $rule, string $key): array
    {
        if (!array_key_exists($key, $rule)) {
            return [null, null];
        }

        $value = $rule[$key];
        $message = $rule['messages'][$key] ?? null;

        if (is_array($value) && array_is_list($value) && count($value) >= 1 && !is_callable($value)) {
            return [$value[0], $value[1] ?? $message];
        }

        return [$value, $message];
    }

    private static function matchesType(mixed $value, string|array $type): bool
    {
        if (is_array($type)) {
            foreach ($type as $singleType) {
                if (Schema::typeMatches($value, $singleType)) {
                    return true;
                }
            }

            return false;
        }

        return Schema::typeMatches($value, $type);
    }

    private static function comparable(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_object($value) && method_exists($value, 'toDateTime')) {
            $date = $value->toDateTime();

            return $date instanceof DateTimeInterface ? $date->getTimestamp() : null;
        }

        return null;
    }

    private static function matchesRegex(string $pattern, string $value): bool
    {
        if ($pattern === '') {
            return false;
        }

        if (@preg_match($pattern, '') !== false) {
            return preg_match($pattern, $value) === 1;
        }

        $escaped = str_replace('/', '\/', $pattern);

        return @preg_match('/'.$escaped.'/u', $value) === 1;
    }

    private static function stableKey(mixed $value): string
    {
        if (is_scalar($value) || $value === null) {
            return get_debug_type($value).':'.var_export($value, true);
        }

        return get_debug_type($value).':'.serialize($value);
    }

    /**
     * Validate and sanitize/cast a MongoDB update payload (operators,
     * replacement document, or aggregation pipeline).
     *
     * @param array<string|int, mixed>|object $update
     * @return array<string|int, mixed>
     *
     * @throws ValidationException
     */
    public static function validateUpdate(mixed $update, Metadata $meta): array
    {
        if (is_object($update)) {
            $update = Bson::toArray($update);
        }

        if (!is_array($update) || $update === []) {
            return [];
        }

        if (array_is_list($update)) {
            return self::validatePipelineUpdate($update, $meta);
        }

        $hasOperator = false;

        foreach (array_keys($update) as $key) {
            if (is_string($key) && str_starts_with($key, '$')) {
                $hasOperator = true;
                break;
            }
        }

        if (!$hasOperator) {
            return self::validateReplacement($update, $meta);
        }

        $errors = [];
        $sanitized = [];

        foreach ($update as $operator => $payload) {
            if (!is_string($operator) || !is_array($payload)) {
                $sanitized[$operator] = $payload;
                continue;
            }

            $sanitizedPayload = match ($operator) {
                '$set', '$setOnInsert' => self::validateSetOperator($operator, $payload, $meta, $errors),
                '$unset' => self::validateUnsetOperator($payload, $meta, $errors),
                '$inc', '$mul' => self::validateNumericOperator($operator, $payload, $meta, $errors),
                '$min', '$max' => self::validateMinMaxOperator($operator, $payload, $meta, $errors),
                '$push', '$addToSet' => self::validateArrayAddOperator($operator, $payload, $meta, $errors),
                '$pull', '$pullAll' => self::validateArrayPullOperator($operator, $payload, $meta, $errors),
                '$pop' => self::validatePopOperator($payload, $meta, $errors),
                '$rename' => self::validateRenameOperator($payload, $meta, $errors),
                '$currentDate' => self::validateCurrentDateOperator($payload, $meta, $errors),
                default => $payload,
            };

            if ($sanitizedPayload !== []) {
                $sanitized[$operator] = $sanitizedPayload;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $sanitized;
    }

    /**
     * @param array<string|int, mixed> $update
     * @return array<string|int, mixed>
     */
    private static function validatePipelineUpdate(array $update, Metadata $meta): array
    {
        $errors = [];
        $pipeline = [];

        foreach ($update as $stage) {
            if (!is_array($stage)) {
                $pipeline[] = $stage;
                continue;
            }

            $sanitizedStage = [];

            foreach ($stage as $operator => $payload) {
                if (!is_string($operator) || !is_array($payload)) {
                    $sanitizedStage[$operator] = $payload;
                    continue;
                }

                $sanitizedStage[$operator] = match ($operator) {
                    '$set', '$addFields' => self::validateSetOperator($operator, $payload, $meta, $errors),
                    '$unset' => self::validatePipelineUnset($payload, $meta, $errors),
                    default => $payload,
                };
            }

            $pipeline[] = $sanitizedStage;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $pipeline;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private static function validateReplacement(array $document, Metadata $meta): array
    {
        $document = Schema::filterStrictDocument($document, $meta->schema, $meta->strict);
        $cast = [];

        foreach ($document as $field => $value) {
            $rule = $meta->schema[$field] ?? null;

            if (is_array($rule)) {
                $value = Schema::castValue($value, $rule);
                $value = Schema::toBsonValue($value, $rule);
            }

            $cast[$field] = $value;
        }

        $validationDocument = [];

        foreach ($cast as $field => $value) {
            $rule = $meta->schema[$field] ?? null;
            $validationDocument[$field] = is_array($rule) ? Schema::castValue($value, $rule) : $value;
        }

        self::validateDocument($validationDocument, $meta);

        return $cast;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateSetOperator(string $operator, array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = Bson::toArray($value);
                continue;
            }

            $cast = Schema::castValue($value, $rule);
            $localErrors = [];

            if ($cast === null) {
                if ((bool) ($rule['required'] ?? false)) {
                    $errors[$path][] = "The {$path} field is required.";
                }
            } elseif ((bool) ($rule['required'] ?? false) && is_string($cast) && $cast === '') {
                $errors[$path][] = "The {$path} field is required.";
            } else {
                self::validateRule($path, $cast, $rule, [], $localErrors);
            }

            foreach ($localErrors as $field => $messages) {
                foreach ($messages as $message) {
                    $errors[$field][] = $message;
                }
            }

            $sanitized[$path] = Schema::toBsonValue($cast, $rule);
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateUnsetOperator(array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = $value;
                continue;
            }

            if ((bool) ($rule['required'] ?? false)) {
                $errors[$path][] = "The {$path} field is required and cannot be unset.";
                continue;
            }

            $sanitized[$path] = $value;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validatePipelineUnset(array $payload, Metadata $meta, array &$errors): array
    {
        $paths = [];

        foreach ($payload as $key => $value) {
            if (is_int($key)) {
                $paths[] = (string) $value;
            } else {
                $paths[] = (string) $key;
            }
        }

        $sanitized = [];

        foreach ($paths as $path) {
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if (!$meta->strict) {
                    $sanitized[] = $path;
                }

                continue;
            }

            if ((bool) ($rule['required'] ?? false)) {
                $errors[$path][] = "The {$path} field is required and cannot be unset.";
                continue;
            }

            $sanitized[] = $path;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateNumericOperator(string $operator, array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = $value;
                continue;
            }

            $type = $rule['type'] ?? 'mixed';
            $numeric = $type === 'int' || $type === 'float'
                || (is_array($type) && (in_array('int', $type, true) || in_array('float', $type, true)));

            if (!$numeric) {
                $errors[$path][] = "The {$path} field must be numeric to use {$operator}.";
                continue;
            }

            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                $errors[$path][] = "The {$operator} value for {$path} must be a number.";
                continue;
            }

            $cast = Schema::castValue($value, $rule);
            $sanitized[$path] = $cast;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateMinMaxOperator(string $operator, array $payload, Metadata $meta, array &$errors): array
    {
        return self::validateSetOperator($operator, $payload, $meta, $errors);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateArrayAddOperator(string $operator, array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = $value;
                continue;
            }

            $type = $rule['type'] ?? 'mixed';
            $isArray = $type === 'array' || (is_array($type) && in_array('array', $type, true));

            if (!$isArray) {
                $errors[$path][] = "The {$path} field must be an array to use {$operator}.";
                continue;
            }

            $itemRule = isset($rule['items']) && is_array($rule['items'])
                ? $rule['items']
                : ['type' => 'mixed'];

            if (is_array($value) && array_key_exists('$each', $value)) {
                $each = $value['$each'];

                if (!is_array($each)) {
                    $errors[$path][] = "The {$path}.\$each value must be an array.";
                    continue;
                }

                $castItems = [];
                $index = 0;

                foreach ($each as $item) {
                    $itemPath = $path.'.'.$index++;
                    $castItem = Schema::castValue($item, $itemRule);
                    $localErrors = [];
                    self::validateRule($itemPath, $castItem, $itemRule, [], $localErrors);

                    foreach ($localErrors as $field => $messages) {
                        foreach ($messages as $message) {
                            $errors[$field][] = $message;
                        }
                    }

                    $castItems[] = Schema::toBsonValue($castItem, $itemRule);
                }

                $newValue = $value;
                $newValue['$each'] = $castItems;
                $sanitized[$path] = $newValue;
                continue;
            }

            $castItem = Schema::castValue($value, $itemRule);
            $localErrors = [];
            self::validateRule($path.'.$', $castItem, $itemRule, [], $localErrors);

            foreach ($localErrors as $field => $messages) {
                foreach ($messages as $message) {
                    $errors[$field][] = $message;
                }
            }

            $sanitized[$path] = Schema::toBsonValue($castItem, $itemRule);
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateArrayPullOperator(string $operator, array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = $value;
                continue;
            }

            $type = $rule['type'] ?? 'mixed';
            $isArray = $type === 'array' || (is_array($type) && in_array('array', $type, true));

            if (!$isArray) {
                $errors[$path][] = "The {$path} field must be an array to use {$operator}.";
                continue;
            }

            if ($operator === '$pullAll' && is_array($value) && isset($rule['items']) && is_array($rule['items'])) {
                $castItems = [];

                foreach ($value as $item) {
                    $castItems[] = Schema::toBsonValue(Schema::castValue($item, $rule['items']), $rule['items']);
                }

                $sanitized[$path] = $castItems;
                continue;
            }

            $sanitized[$path] = $value;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validatePopOperator(array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = $value;
                continue;
            }

            $type = $rule['type'] ?? 'mixed';
            $isArray = $type === 'array' || (is_array($type) && in_array('array', $type, true));

            if (!$isArray) {
                $errors[$path][] = "The {$path} field must be an array to use \$pop.";
                continue;
            }

            if (!in_array($value, [1, -1], true)) {
                $errors[$path][] = "The \$pop value for {$path} must be 1 or -1.";
                continue;
            }

            $sanitized[$path] = $value;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateRenameOperator(array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $from => $to) {
            $from = (string) $from;

            if (!is_string($to) || $to === '') {
                $errors[$from][] = "The target of \$rename for {$from} must be a non-empty path.";
                continue;
            }

            if ($meta->strict && Schema::resolveRule($meta->schema, $from) === null) {
                continue;
            }

            $sanitized[$from] = $to;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function validateCurrentDateOperator(array $payload, Metadata $meta, array &$errors): array
    {
        $sanitized = [];

        foreach ($payload as $path => $value) {
            $path = (string) $path;
            $rule = Schema::resolveRule($meta->schema, $path);

            if ($rule === null) {
                if ($meta->strict) {
                    continue;
                }

                $sanitized[$path] = $value;
                continue;
            }

            $type = $rule['type'] ?? 'mixed';
            $isDate = $type === 'date' || (is_array($type) && in_array('date', $type, true));

            if (!$isDate) {
                $errors[$path][] = "The {$path} field must be a date to use \$currentDate.";
                continue;
            }

            $sanitized[$path] = $value;
        }

        return $sanitized;
    }

    /**
     * Cast query filter values using the model schema (Mongoose query casting).
     *
     * @param array<string|int, mixed>|object $filter
     * @return array<string|int, mixed>
     */
    public static function castFilter(mixed $filter, ?Metadata $meta): array
    {
        if (is_object($filter)) {
            $filter = Bson::toArray($filter);
        }

        if (!is_array($filter)) {
            return [];
        }

        if ($meta === null) {
            return $filter;
        }

        return self::castEmbeddedFilter($filter, $meta->schema);
    }

    /**
     * @param array<string|int, mixed> $filter
     * @param array<string, mixed> $schema
     * @return array<string|int, mixed>
     */
    private static function castEmbeddedFilter(array $filter, array $schema): array
    {
        $result = [];

        foreach ($filter as $key => $value) {
            if ($key === '$and' || $key === '$or' || $key === '$nor') {
                $parts = is_array($value) ? array_values($value) : [$value];
                $castParts = [];

                foreach ($parts as $part) {
                    $castParts[] = is_array($part) ? self::castEmbeddedFilter($part, $schema) : $part;
                }

                $result[$key] = $castParts;
                continue;
            }

            if (is_string($key) && str_starts_with($key, '$')) {
                $result[$key] = $value;
                continue;
            }

            $field = (string) $key;
            $rule = Schema::resolveRule($schema, $field);

            if ($rule === null) {
                $result[$key] = $value;
                continue;
            }

            $result[$key] = self::castCondition($value, $rule);
        }

        return $result;
    }

    private static function castCondition(mixed $value, array $rule): mixed
    {
        if (is_array($value) && self::isOperatorDocument($value)) {
            $result = [];

            foreach ($value as $operator => $operand) {
                $result[$operator] = match ($operator) {
                    '$in', '$nin', '$all' => self::castOperandList($operand, $rule),
                    '$eq', '$ne', '$gt', '$gte', '$lt', '$lte' => self::castOperand($operand, $rule),
                    '$not' => is_array($operand) && self::isOperatorDocument($operand)
                        ? self::castCondition($operand, $rule)
                        : self::castOperand($operand, $rule),
                    '$elemMatch' => isset($rule['items']) && is_array($rule['items']) && is_array($operand)
                        ? (isset($rule['items']['schema']) && is_array($rule['items']['schema'])
                            ? self::castEmbeddedFilter($operand, $rule['items']['schema'])
                            : self::castCondition($operand, $rule['items']))
                        : $operand,
                    '$regex', '$options', '$exists', '$size', '$mod', '$type' => $operand,
                    default => $operand,
                };
            }

            return $result;
        }

        return self::castOperand($value, $rule);
    }

    private static function castOperandList(mixed $value, array $rule): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $itemRule = ($rule['type'] ?? null) === 'array' && isset($rule['items']) && is_array($rule['items'])
            ? $rule['items']
            : $rule;

        $result = [];

        foreach ($value as $item) {
            $result[] = self::castOperand($item, $itemRule);
        }

        return $result;
    }

    private static function castOperand(mixed $value, array $rule): mixed
    {
        $cast = Schema::castValue($value, $rule);

        return Schema::toBsonValue($cast, $rule);
    }

    /**
     * @param array<mixed> $value
     */
    private static function isOperatorDocument(array $value): bool
    {
        if ($value === [] || array_is_list($value)) {
            return false;
        }

        foreach (array_keys($value) as $key) {
            if (is_string($key) && str_starts_with($key, '$')) {
                return true;
            }
        }

        return false;
    }
}
