<?php

namespace Ryra\Core\Container\Proxy;

/**
 * General helper for generators: convert type / default value from Reflection to PHP code.
 * Only used when generating proxy, not running at runtime.
 */
trait ExportsCode
{
    /**
     * The PHP code of the default value, or null if not representable, is safe.
     */
    protected function defaultValueCode(\ReflectionParameter $param, \ReflectionClass $class): ?string
    {
        if (!$param->isDefaultValueAvailable()) {
            return null;
        }

        // Class constant: holds a reference so the proxy always gets the latest value.
        // Global constant: write the value directly (the return name may have a namespace attached even though it is actually a global fallback).
        if ($param->isDefaultValueConstant() && \str_contains($name = $param->getDefaultValueConstantName(), '::')) {
            if (\str_starts_with($name, 'self::') || \str_starts_with($name, 'static::')) {
                $name = $class->getName() . \substr($name, \strpos($name, '::'));
            } elseif (\str_starts_with($name, 'parent::')) {
                $name = $class->getParentClass()->getName() . \substr($name, \strpos($name, '::'));
            }
            return '\\' . \ltrim($name, '\\');
        }

        return $this->exportValue($param->getDefaultValue());
    }

    protected function exportValue(mixed $value): ?string
    {
        if (\is_null($value) || \is_scalar($value)) {
            return \var_export($value, true);
        }

        if ($value instanceof \UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }

        if (\is_array($value)) {
            $items = [];
            foreach ($value as $k => $v) {
                $code = $this->exportValue($v);
                if ($code === null) {
                    return null;
                }
                $items[] = \var_export($k, true) . ' => ' . $code;
            }
            return '[' . \implode(', ', $items) . ']';
        }

        // Object created with `new` in default value: cannot be safely generated.
        return null;
    }

    /**
     * The PHP code of the attribute list (eg: "#[\A('x'), \B(name: 1)] "), so that the generated class remains the same
     * metadata of the original class. null if there are parameters that cannot be exported (objects created with `new`).
     *
     * @param \ReflectionAttribute[] $attributes
     */
    protected function attributesCode(array $attributes): ?string
    {
        if ($attributes === []) {
            return '';
        }

        $items = [];
        foreach ($attributes as $attribute) {
            $args = [];
            foreach ($attribute->getArguments() as $key => $value) {
                $code = $this->exportValue($value);
                if ($code === null) {
                    return null;
                }
                $args[] = \is_string($key) ? "{$key}: {$code}" : $code;
            }
            $items[] = '\\' . $attribute->getName() . ($args ? '(' . \implode(', ', $args) . ')' : '');
        }

        return '#[' . \implode(', ', $items) . '] ';
    }

    /**
     * The PHP code of a declared type. self/parent is changed to an absolute class name
     * (because in the generated child class, self will point to the proxy).
     */
    protected function typeCode(?\ReflectionType $type, \ReflectionClass $scope): string
    {
        if ($type === null) {
            return '';
        }

        if ($type instanceof \ReflectionUnionType) {
            return \implode('|', \array_map(
                fn(\ReflectionType $t) => $t instanceof \ReflectionIntersectionType
                    ? '(' . $this->typeCode($t, $scope) . ')'
                    : $this->typeCode($t, $scope),
                $type->getTypes(),
            ));
        }

        if ($type instanceof \ReflectionIntersectionType) {
            return \implode('&', \array_map(fn(\ReflectionType $t) => $this->typeCode($t, $scope), $type->getTypes()));
        }

        /** @var \ReflectionNamedType $type */
        $name = $type->getName();
        $lower = \strtolower($name);
        if ($lower === 'self') {
            $name = '\\' . $scope->getName();
        } elseif ($lower === 'parent') {
            $name = '\\' . $scope->getParentClass()->getName();
        } elseif (!$type->isBuiltin() && $lower !== 'static') {
            $name = '\\' . $name;
        }

        $nullable = $type->allowsNull() && !\in_array($lower, ['mixed', 'null'], true);

        return ($nullable ? '?' : '') . $name;
    }
}
