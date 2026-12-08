<?php

namespace Ryra\Core\Route\Versioning;

enum VersioningType: string
{
    /**
     * Turn off versioning, all routes are registered as usual.
     */
    case None = 'none';

    /**
     * Version is in url: /api/v1/tours
     */
    case Uri = 'uri';

    /**
     * Version is in the header: X-API-Version: 1
     */
    case Header = 'header';

    /**
     * Version is in the Accept header: Accept: application/json;v=1
     */
    case MediaType = 'media_type';

    /**
     * Version is taken from callable configuration in config/routing.php
     */
    case Custom = 'custom';

    public static function from_(string|self|null $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return self::tryFrom(\mb_strtolower((string) $value)) ?? self::None;
    }
}
