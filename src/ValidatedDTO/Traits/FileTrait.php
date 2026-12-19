<?php

namespace Ryra\Core\ValidatedDTO\Traits;

use Symfony\Component\Mime\MimeTypes;
use Ryra\Core\Http\File\File;
use Ryra\Core\Http\File\UploadedFile;

trait FileTrait
{   
    /**
     * Check the $value is uploaded file
     */
    public function isUploadedFile(mixed $value): bool
    {
        return $value instanceof UploadedFile;
    }

    /**
     * Resolve uploaded file value
     */
    public function resolveUploadedFileValue(mixed $value): ?array
    {
        return null;
    }

    /**
     * Get the readable path of the value, null when there is nothing to read.
     */
    protected function resolvePath(mixed $value): ?string
    {
        if ($this->isUploadedFile($value)) {
            if ($value->getError() !== \UPLOAD_ERR_OK) {
                return null;
            }

            $path = $value->getPathname();
        } elseif ($value instanceof File) {
            $path = $value->getPathname();
        } elseif (\is_string($value) && $value !== '') {
            $path = $value;
        } else {
            return null;
        }

        return \is_file($path) && \is_readable($path) ? $path : null;
    }

    /**
     * Guess the mime type from the content of the file.
     */
    protected function detectMimeType(string $path): ?string
    {
        $mimeType = MimeTypes::getDefault()->guessMimeType($path);

        return $mimeType ? \strtolower($mimeType) : null;
    }

    /**
     * Get the mime type of the file content.
     *
     * The client mime type can be forged, so it is never used.
     */
    protected function resolveMimeType(mixed $value): ?string
    {
        $path = $this->resolvePath($value);

        return $path === null ? null : $this->detectMimeType($path);
    }
}
