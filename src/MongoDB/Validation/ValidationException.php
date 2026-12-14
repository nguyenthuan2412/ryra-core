<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Validation;

use RuntimeException;

/**
 * Thrown when a MongoDB document or update payload fails schema validation.
 */
final class ValidationException extends RuntimeException
{
    /**
     * @param array<string, list<string>> $errors
     */
    public function __construct(
        private readonly array $errors = [],
        ?string $message = null,
    ) {
        parent::__construct($message ?? self::buildMessage($errors));
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @return list<string>
     */
    public function errorsFor(string $field): array
    {
        return $this->errors[$field] ?? [];
    }

    public function firstError(?string $field = null): ?string
    {
        if ($field !== null) {
            return $this->errors[$field][0] ?? null;
        }

        foreach ($this->errors as $messages) {
            if ($messages !== []) {
                return $messages[0];
            }
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $errors
     */
    private static function buildMessage(array $errors): string
    {
        if ($errors === []) {
            return 'The given data was invalid.';
        }

        $parts = [];

        foreach ($errors as $field => $messages) {
            foreach ($messages as $message) {
                $parts[] = $field === '' ? $message : $field.': '.$message;
            }
        }

        return 'Validation failed: '.implode('; ', $parts);
    }
}
