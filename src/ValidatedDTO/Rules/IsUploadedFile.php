<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Traits\FileTrait;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsUploadedFile extends Rule
{
    use FileTrait;

    /**
     * @param int|null $maxSize Maximum size in bytes
     * @param int|null $minSize Minimum size in bytes
     * @param string[] $allowedTypes Allowed mime types, checked on the file content
     */
    public function __construct(
        protected ?int $maxSize = null,
        protected ?int $minSize = null,
        protected array $allowedTypes = [],
        protected string $message = 'The :attribute is not valid uploaded file'
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        if (!$this->isUploadedFile($value) || $value->getError() !== \UPLOAD_ERR_OK) {
            return false;
        }

        $size = $value->getSize();
        if ($this->maxSize !== null && $size > $this->maxSize) {
            return false;
        }

        if ($this->minSize !== null && $size < $this->minSize) {
            return false;
        }

        return !$this->allowedTypes || \in_array($this->resolveMimeType($value), $this->allowedTypes, true);
    }
}