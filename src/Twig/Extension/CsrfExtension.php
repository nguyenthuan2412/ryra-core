<?php

namespace Ryra\Core\Twig\Extension;

use Twig\Extension\AbstractExtension;
use Ryra\Core\Session\Facade\Session;
use Twig\TwigFunction;
use Twig\TwigFilter;

class CsrfExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('csrf_token', [static::class, 'generateCsrfToken'], ['is_safe' => ['html']]),
            new TwigFunction('csrf_value', [static::class, 'token'], ['is_safe' => ['html']]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('csrf_token', [static::class, 'generateCsrfToken'], ['is_safe' => ['html']]),
        ];
    }

    public static function generateCsrfToken(?string $name = null): string
    {
        $name = $name ?: '_token';

        return "<input type='hidden' name='{$name}' value='" . htmlspecialchars(self::token(), ENT_QUOTES) . "' />";
    }

    public static function token(): string
    {
        return Session::token();
    }
}
