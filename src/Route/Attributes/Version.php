<?php

namespace Ryra\Core\Route\Attributes;

use Attribute;
use Ryra\Core\Collection\Arr;

/**
 * Declare version for controller (#[Group]) or for each action.
 *
 * The version declared in the method will override the version declared in the class.
 * Use Version::NEUTRAL to make the route work for all versions.
 *
 * #[Version(1)]
 * #[Version([1, 2])]
 * #[Version(Version::NEUTRAL)]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class Version
{
    /**
     * Routes are not tied to any version, they are always matched.
     */
    public const NEUTRAL = '__VERSION_NEUTRAL__';

    /**
     * Version list, null element means version neutral.
     *
     * @var array<int, string|null>
     */
    public readonly array $versions;

    public function __construct(string|int|array $versions)
    {
        $versions = \array_map(static function (string|int $version): ?string {
            $version = \mb_trim((string) $version);

            return ($version === '' || $version === self::NEUTRAL) ? null : $version;
        }, Arr::wrap($versions));

        $this->versions = \array_values(\array_unique($versions, SORT_REGULAR));
    }

    /**
     * @return array<int, string|null>
     */
    public function getVersions(): array
    {
        return $this->versions;
    }
}
