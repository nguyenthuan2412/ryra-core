<?php

namespace Ryra\Core\Image\Support;

use Ryra\Core\Image\Exceptions\ImageException;

/**
 * Parses the colour formats accepted by every driver:
 * '#rgb', '#rrggbb', '#rrggbbaa', 'rgb(...)'/array, int 0xRRGGBB, named colours.
 */
final class Color
{
    /** @var array<string, array{0:int,1:int,2:int,3:float}> */
    private const NAMED = [
        'transparent' => [0, 0, 0, 0.0],
        'white'       => [255, 255, 255, 1.0],
        'black'       => [0, 0, 0, 1.0],
        'red'         => [255, 0, 0, 1.0],
        'green'       => [0, 128, 0, 1.0],
        'blue'        => [0, 0, 255, 1.0],
        'yellow'      => [255, 255, 0, 1.0],
        'cyan'        => [0, 255, 255, 1.0],
        'magenta'     => [255, 0, 255, 1.0],
        'gray'        => [128, 128, 128, 1.0],
        'grey'        => [128, 128, 128, 1.0],
        'navy'        => [0, 0, 128, 1.0],
    ];

    /**
     * @return array{0:int,1:int,2:int,3:float} [red, green, blue, alpha 0..1]
     */
    public static function parse(mixed $color): array
    {
        if (is_array($color)) {
            $alpha = $color[3] ?? 1.0;
            $alpha = is_numeric($alpha) ? (float) $alpha : 1.0;

            return [
                self::clampByte((int) ($color[0] ?? 0)),
                self::clampByte((int) ($color[1] ?? 0)),
                self::clampByte((int) ($color[2] ?? 0)),
                $alpha > 1.0 ? $alpha / 255 : $alpha,
            ];
        }

        if (is_int($color)) {
            return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF, 1.0];
        }

        $value = strtolower(trim((string) $color));

        if (isset(self::NAMED[$value])) {
            return self::NAMED[$value];
        }

        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m)) {
            $hex = $m[1];

            if (strlen($hex) === 3 || strlen($hex) === 4) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2]
                    . (isset($hex[3]) ? $hex[3] . $hex[3] : '');
            }

            return [
                (int) hexdec(substr($hex, 0, 2)),
                (int) hexdec(substr($hex, 2, 2)),
                (int) hexdec(substr($hex, 4, 2)),
                strlen($hex) === 8 ? hexdec(substr($hex, 6, 2)) / 255 : 1.0,
            ];
        }

        if (preg_match('/^rgba?\(([^)]+)\)$/', $value, $m)) {
            $parts = array_map('trim', explode(',', $m[1]));

            return [
                self::clampByte((int) ($parts[0] ?? 0)),
                self::clampByte((int) ($parts[1] ?? 0)),
                self::clampByte((int) ($parts[2] ?? 0)),
                isset($parts[3]) ? (float) $parts[3] : 1.0,
            ];
        }

        throw new ImageException("Invalid colour: {$value}");
    }

    private static function clampByte(int $value): int
    {
        return max(0, min(255, $value));
    }
}
