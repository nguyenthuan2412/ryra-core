<?php

namespace Ryra\Core\Image\Contracts;

/**
 * A driver is a thin, stateful wrapper around one decoded image.
 *
 * All geometry decisions (aspect ratios, fit modes, gravity) belong to the
 * caller, so a driver only exposes the low level primitives it can execute
 * natively. That keeps the pipeline at exactly one delegation hop:
 * Image -> Driver.
 */
interface DriverInterface
{
    public static function load(string $path): static;

    public static function fromBytes(string $bytes): static;

    public static function blank(int $width, int $height, mixed $background = 'transparent'): static;

    /** Engine identifier: gd|imagick|pixelforge. */
    public function name(): string;

    public function width(): int;

    public function height(): int;

    public function sourceFormat(): ?string;

    /**
     * @param string $fit fill|cover|contain|inside|outside
     */
    public function resize(
        int $width,
        int $height,
        string $fit = 'fill',
        string $position = 'center',
        mixed $background = 'transparent'
    ): void;

    public function crop(int $left, int $top, int $width, int $height): void;

    /** Clockwise rotation, canvas expands to fit. */
    public function rotate(float $angle, mixed $background = 'transparent'): void;

    /** Mirror horizontally (left <-> right). */
    public function flip(): void;

    /** Mirror vertically (top <-> bottom). */
    public function flop(): void;

    /** @param int $level -100..100 */
    public function brightness(int $level): void;

    /** @param int $level -100..100 */
    public function contrast(int $level): void;

    public function gamma(float $gamma): void;

    public function greyscale(): void;

    /** @param int $alpha 0..100 */
    public function colorize(int $red, int $green, int $blue, int $alpha = 0): void;

    /** @param int $amount 0..100 */
    public function blur(int $amount): void;

    /** @param int $amount 0..100 */
    public function sharpen(int $amount): void;

    public function encode(string $format, array $options = []): string;

    public function save(string $path, string $format, array $options = []): bool;

    public function destroy(): void;
}
