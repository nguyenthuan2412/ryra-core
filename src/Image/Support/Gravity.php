<?php

namespace Ryra\Core\Image\Support;

/**
 * Normalises the crop/pad gravity names used by sharp, Intervention and ImageMagick.
 */
final class Gravity
{
    /** @var array<string, array{0:float,1:float}> */
    private const ANCHORS = [
        'northwest' => [0.0, 0.0],
        'north'     => [0.5, 0.0],
        'northeast' => [1.0, 0.0],
        'west'      => [0.0, 0.5],
        'center'    => [0.5, 0.5],
        'east'      => [1.0, 0.5],
        'southwest' => [0.0, 1.0],
        'south'     => [0.5, 1.0],
        'southeast' => [1.0, 1.0],
    ];

    public static function normalise(string $position): string
    {
        $value = strtolower(trim($position));
        $value = preg_replace('/[\s_\-]+/', ' ', $value) ?? $value;

        $aliases = [
            'top left'     => 'northwest',
            'left top'     => 'northwest',
            'top'          => 'north',
            'top center'   => 'north',
            'top centre'   => 'north',
            'top right'    => 'northeast',
            'right top'    => 'northeast',
            'north east'   => 'northeast',
            'east north'   => 'northeast',
            'north west'   => 'northwest',
            'west north'   => 'northwest',
            'south east'   => 'southeast',
            'east south'   => 'southeast',
            'south west'   => 'southwest',
            'west south'   => 'southwest',
            'left'         => 'west',
            'left center'  => 'west',
            'left centre'  => 'west',
            'center'       => 'center',
            'centre'       => 'center',
            'middle'       => 'center',
            'right'        => 'east',
            'right center' => 'east',
            'right centre' => 'east',
            'bottom left'  => 'southwest',
            'left bottom'  => 'southwest',
            'bottom'       => 'south',
            'bottom center' => 'south',
            'bottom centre' => 'south',
            'bottom right' => 'southeast',
            'right bottom' => 'southeast',
        ];

        return $aliases[$value] ?? (isset(self::ANCHORS[$value]) ? $value : 'center');
    }

    /**
     * Top-left offset that places an object of $width x $height inside $containerWidth x $containerHeight.
     *
     * @return array{0:int,1:int}
     */
    public static function offset(
        string $position,
        int $containerWidth,
        int $containerHeight,
        int $width,
        int $height
    ): array {
        [$ax, $ay] = self::ANCHORS[self::normalise($position)];

        return [
            (int) round(($containerWidth - $width) * $ax),
            (int) round(($containerHeight - $height) * $ay),
        ];
    }
}
