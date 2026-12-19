<?php

namespace Ryra\Core\ValidatedDTO;

use Ryra\Core\ValidatedDTO\Traits\FileTrait;

abstract class Rule
{
    use FileTrait;

    protected string $message;

    protected bool $preRenderMesage = false;

    protected ?string $schema = null;

    public function setSchema(string $schema): void
    {
        $this->schema = $schema;
    }

    public function getSchema(): string
    {
        return $this->schema;
    }

    abstract public function check(mixed &$value, array &$values, Property $property): bool;

    public function message(mixed $value, string $attribute): string
    {
        if (!$this->preRenderMesage) {
            $this->message = $this->preRenderMesage($this->message, $attribute);
        }

        $message = $this->message;
        if (is_scalar($value)) {
            $message = str_replace(':value', $value, $message);
        }

        return $message;
    }

    protected function preRenderMesage(string $message, string $attribute): string
    {
        $message = str_replace(':attribute', $attribute, $message);
        $properties = get_object_vars($this);
        unset($properties['message']);
        $properties = array_keys($properties);
        foreach ($properties as $property) {
            $method = sprintf("render%sText", ucfirst($property));
            if (method_exists($this, $method)) {
                $message = str_replace(":$property", $this->{$method}(), $message);
                continue;
            }

            if (is_scalar($this->{$property})) {
                $message = str_replace(":$property", (string) $this->{$property}, $message);
            }
        }
        $this->preRenderMesage = true;
        return $message;
    }

    /**
     * Compare like `==`, without the type juggling that lets `true` equal any text or null equal 0.
     */
    protected function looselyEquals(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }

        if ($a === null || $b === null) {
            return ($a ?? $b) === '';
        }

        if (\is_bool($a) || \is_bool($b)) {
            // A boolean only equals its numeric form, e.g. "1" of a form.
            $a = \is_bool($a) ? (int) $a : $a;
            $b = \is_bool($b) ? (int) $b : $b;

            return \is_numeric($a) && \is_numeric($b) && $a == $b;
        }

        return \is_object($a) === \is_object($b) && $a == $b;
    }

    /**
     * Render a list of values for the error message.
     */
    protected function implodeValues(array $values): string
    {
        return \implode(',', \array_map(fn($value) => match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            \is_string($value) => $value,
            default => \json_encode($value),
        }, $values));
    }
}
