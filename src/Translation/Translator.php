<?php

namespace Ryra\Core\Translation;

use Ryra\Core\Translation\Exceptions\TranslationException;
use Ryra\Core\Contracts\Translation\MessageSelector;
use Ryra\Core\Contracts\Translation\ClearableLoader;
use Ryra\Core\Contracts\Translation\Loader;
use Ryra\Core\Context\Context;
use Ryra\Core\Coroutine\Coroutine;

class Translator implements \Ryra\Core\Contracts\Translation\Translator
{
    /**
     * Default fallback locale.
     */
    protected string $fallback;

    /**
     * Default locale (used when Context has no locale).
     */
    protected string $defaultLocale;

    /**
     * Loaded translations cache.
     * Structure: [locale][namespace] => translations array
     *
     * @var array<string, array<string, array>>
     */
    protected array $loaded = [];

    /**
     * Locale set outside a coroutine (console commands, tests), where Context
     * stores nothing. Requests never see it.
     */
    protected ?string $localeOutsideCoroutine = null;

    /**
     * How many groups without translations to remember, so that keys built
     * from user input cannot fill the memory of the worker.
     */
    protected const MAX_MISSING = 1000;

    /**
     * Groups known to have no translations: "locale|namespace" => true.
     *
     * @var array<string, true>
     */
    protected array $missing = [];

    /**
     * Key separator for nested keys.
     */
    protected string $keySeparator = '.';

    /**
     * Create a new translator instance.
     */
    public function __construct(
        protected Loader $loader,
        protected MessageSelector $selector,
        string $defaultLocale = 'vi',
        string $fallback = 'en'
    ) {
        $this->defaultLocale = $defaultLocale;
        $this->fallback = $fallback;
    }

    /**
     * {@inheritdoc}
     *
     * Key format: "namespace.key.subkey" or just "key" (uses 'messages' namespace)
     *
     * If params contains 'count' and translation contains '|', auto-pluralize.
     */
    public function get(string $key, array $params = [], ?string $locale = null): string|array
    {
        $locale = $locale ?? $this->getLocale();

        $translation = $this->find($key, $locale);

        // Fallback to fallback locale if not found
        if ($translation === null && $locale !== $this->fallback) {
            // From here on the text is in the fallback language, and so are its plural rules
            $locale = $this->fallback;
            $translation = $this->find($key, $locale);
        }

        // Return key if translation not found
        if ($translation === null) {
            return $key;
        }

        // If translation is array, return as-is (for nested translations)
        if (is_array($translation)) {
            return $translation;
        }

        // Auto-pluralize if params has 'count' and translation has '|'
        if (array_key_exists('count', $params) && str_contains($translation, '|')) {
            $translation = $this->selector->choose($translation, $this->toNumber($params['count']), $locale);
        }

        // Replace parameters
        return $this->replaceParameters($translation, $params);
    }

    /**
     * {@inheritdoc}
     */
    public function has(string $key, ?string $locale = null): bool
    {
        return $this->find($key, $locale ?? $this->getLocale()) !== null
            || $this->find($key, $this->fallback) !== null;
    }

    /**
     * {@inheritdoc}
     *
     * The locale of the current coroutine, else the default locale.
     */
    public function getLocale(): string
    {
        if (Coroutine::id() <= 0) {
            return $this->localeOutsideCoroutine ?? $this->defaultLocale;
        }

        return Context::get('__locale', $this->defaultLocale);
    }

    /**
     * {@inheritdoc}
     *
     * Sets locale via App (per coroutine via Context).
     *
     * @throws TranslationException If locale is invalid.
     */
    public function setLocale(string $locale): void
    {
        $this->validateLocale($locale);

        if (Coroutine::id() <= 0) {
            $this->localeOutsideCoroutine = $locale;

            return;
        }

        Context::put('__locale', $locale);
    }

    /**
     * {@inheritdoc}
     */
    public function getFallback(): string
    {
        return $this->fallback;
    }

    /**
     * {@inheritdoc}
     *
     * @throws TranslationException If locale is invalid.
     */
    public function setFallback(string $locale): void
    {
        $this->validateLocale($locale);
        $this->fallback = $locale;
    }

    /**
     * Get the default locale.
     *
     * @return string
     */
    public function getDefaultLocale(): string
    {
        return $this->defaultLocale;
    }

    /**
     * Set the default locale, for every request of this worker that does not set its own.
     *
     * @param string $locale
     * @return void
     * @throws TranslationException If locale is invalid.
     */
    public function setDefaultLocale(string $locale): void
    {
        $this->validateLocale($locale);
        $this->defaultLocale = $locale;
    }

    /**
     * {@inheritdoc}
     */
    public function addPath(string $path, ?string $namespace = null): void
    {
        $this->loader->addPath($path, $namespace);
        // Groups loaded before may have more texts in the new path
        $this->forget();
    }

    /**
     * {@inheritdoc}
     */
    public function flush(): void
    {
        // The loader keeps what it read as well
        if ($this->loader instanceof ClearableLoader) {
            $this->loader->clearCache();
        }

        $this->forget();
    }

    /**
     * Forget the loaded translations.
     */
    protected function forget(): void
    {
        $this->loaded = [];
        $this->missing = [];
    }

    /**
     * Get the loader instance.
     *
     * @return Loader
     */
    public function getLoader(): Loader
    {
        return $this->loader;
    }

    /**
     * Get the message selector instance.
     */
    public function getSelector(): MessageSelector
    {
        return $this->selector;
    }

    /**
     * Get available locales from config.
     *
     * @return array<string>
     */
    public function getAvailableLocales(): array
    {
        return \config('translation.available_locales', ['vi', 'en']);
    }

    /**
     * Check if a locale is valid.
     *
     * @param string $locale
     * @return bool
     */
    public function isValidLocale(string $locale): bool
    {
        return in_array($locale, $this->getAvailableLocales(), true);
    }

    /**
     * Validate locale and throw exception if invalid.
     *
     * @param string $locale
     * @return void
     * @throws TranslationException If locale is invalid.
     */
    protected function validateLocale(string $locale): void
    {
        if (!$this->isValidLocale($locale)) {
            throw TranslationException::invalidLocale($locale);
        }
    }

    /**
     * Find the translation of a key in one locale, null if there is none.
     */
    protected function find(string $key, string $locale): mixed
    {
        // Parse key into namespace and item key
        [$namespace, $itemKey] = $this->parseKey($key);
        $translation = $this->getTranslation($namespace, $itemKey, $locale);

        // vendor::file.key, with a path registered by addPath($path, 'vendor')
        if ($translation === null && str_contains($key, '::') && str_contains($itemKey, $this->keySeparator)) {
            [$file, $itemKey] = explode($this->keySeparator, $itemKey, 2);
            $translation = $this->getTranslation($namespace . '::' . $file, $itemKey, $locale);
        }

        return $translation;
    }

    /**
     * Turn the "count" parameter into a number; anything that is not one counts as 0.
     */
    protected function toNumber(mixed $count): int|float
    {
        if (is_array($count) || $count instanceof \Countable) {
            return count($count);
        }

        if ($count instanceof \Stringable) {
            $count = (string) $count;
        }

        return match (true) {
            is_numeric($count) => $count + 0,
            is_bool($count) => (int) $count,
            default => 0,
        };
    }

    /**
     * Parse the key into namespace and item key.
     *
     * @param string $key
     * @return array{0: string, 1: string} [namespace, itemKey]
     */
    protected function parseKey(string $key): array
    {
        // Check if key contains the namespace separator (namespace::key)
        if (str_contains($key, '::')) {
            [$namespace, $itemKey] = explode('::', $key, 2);
            return [$namespace, $itemKey];
        }

        // Check if key contains dot (namespace.key format)
        $firstDotPos = strpos($key, $this->keySeparator);

        if ($firstDotPos !== false) {
            $namespace = substr($key, 0, $firstDotPos);
            $itemKey = substr($key, $firstDotPos + 1);
            return [$namespace, $itemKey];
        }

        // No namespace, use default 'messages'
        return ['messages', $key];
    }

    /**
     * Get the translation value from loaded translations.
     */
    protected function getTranslation(string $namespace, string $key, string $locale): mixed
    {
        // Load namespace if not loaded
        $this->loadNamespace($namespace, $locale);

        // Get translations for this namespace
        $translations = $this->loaded[$locale][$namespace] ?? [];

        // Navigate to the key (supports nested keys like "errors.validation.required")
        return $this->getNestedValue($translations, $key);
    }

    /**
     * Load a namespace for the given locale.
     */
    protected function loadNamespace(string $namespace, string $locale): void
    {
        $missingKey = $locale . '|' . $namespace;

        if (isset($this->loaded[$locale][$namespace]) || isset($this->missing[$missingKey])) {
            return;
        }

        $translations = $this->loader->load($locale, $namespace);

        if ($translations !== []) {
            $this->loaded[$locale][$namespace] = $translations;

            return;
        }

        if (count($this->missing) >= self::MAX_MISSING) {
            $this->missing = [];
        }

        $this->missing[$missingKey] = true;
    }

    /**
     * Get nested value using dot notation.
     */
    protected function getNestedValue(array $array, string $key): mixed
    {
        // If key exists directly, return it
        if (array_key_exists($key, $array)) {
            return $array[$key];
        }

        // Try nested access with dot notation
        $keys = explode($this->keySeparator, $key);
        $value = $array;

        foreach ($keys as $k) {
            if (!is_array($value) || !array_key_exists($k, $value)) {
                return null;
            }
            $value = $value[$k];
        }

        return $value;
    }

    /**
     * Replace parameters in the translation string.
     *
     * Supports both :param and {param} style placeholders.
     */
    protected function replaceParameters(string $translation, array $params): string
    {
        if (empty($params)) {
            return $translation;
        }

        $replacements = [];

        foreach ($params as $key => $value) {
            // Count arrays, skip objects that cannot be printed
            if (!is_scalar($value) && !is_null($value)) {
                if (is_array($value) || $value instanceof \Countable) {
                    $value = count($value);
                } elseif (!$value instanceof \Stringable) {
                    continue;
                }
            }

            $value = (string) $value;

            // Support both :key and key formats
            $cleanKey = ltrim($key, ':');

            // :key format (Laravel style)
            $replacements[':' . $cleanKey] = $value;
            $replacements[':' . mb_strtoupper($cleanKey)] = mb_strtoupper($value);
            $replacements[':' . mb_ucfirst($cleanKey)] = mb_ucfirst($value);

            // {key} format (common in other frameworks)
            $replacements['{' . $cleanKey . '}'] = $value;
        }

        return strtr($translation, $replacements);
    }
}
