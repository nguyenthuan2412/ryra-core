<?php

namespace Ryra\Core\Contracts\Translation;

/**
 * A loader that keeps translations in memory and can forget them.
 */
interface ClearableLoader extends Loader
{
    /**
     * Forget loaded translations: one namespace, one locale, or all of them.
     *
     * @param string|null $locale
     * @param string|null $namespace Ignored without a locale
     * @return void
     */
    public function clearCache(?string $locale = null, ?string $namespace = null): void;
}
