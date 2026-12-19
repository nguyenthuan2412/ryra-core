<?php

namespace Ryra\Core\ValidatedDTO\Traits;

use InvalidArgumentException;
use Ryra\Core\Http\File\UploadedFile;

trait SizeTrait
{
    /**
     * Size of a value: the number itself, the length of a text, the count of an array
     * or the bytes of an uploaded file. Null when the value has no size.
     */
    protected function resolveSize(mixed $value): int|float|null
    {
        if ($value instanceof UploadedFile) {
            return $value->getError() === \UPLOAD_ERR_OK ? $value->getSize() : null;
        }

        if ($value === null || \is_bool($value)) {
            return (int) $value;
        }

        if (\is_array($value)) {
            return \count($value);
        }

        // "0012" is a code and not the number 12
        $isLeadingZeroInt = \is_string($value) && \ctype_digit($value) && \strlen($value) > 1 && $value[0] === '0';
        if (\is_numeric($value) && !$isLeadingZeroInt) {
            return $value + 0;
        }

        return \is_string($value) || $value instanceof \Stringable ? \mb_strlen((string) $value) : null;
    }

    protected function getKilobytesSize(string|int|float $size): float
    {
        if (\is_numeric($size)) {
            return (float) $size / 1024; // Because the default is bytes → KB
        }

        if (!\preg_match('/^(?<number>(\d*\.)?\d+)(?<unit>[BKMGTP])B?$/iD', $size, $match)) {
            throw new InvalidArgumentException('Size is not valid format', 1);
        }

        $exponent = \strpos('BKMGTP', \strtoupper($match['unit'])) - 1;

        return (float) $match['number'] * 1024 ** $exponent;
    }

    /**
     * Check whether value is from $_FILES
     */
    public function isUploadedFileValue(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        $keys = ['name', 'type', 'tmp_name', 'size', 'error'];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $value)) {
                return false;
            }
        }

        return true;
    }
}