<?php

namespace Ryra\Core\Translation\Loader;

use Ryra\Core\Contracts\Translation\ClearableLoader;
use \Ryra\Core\Contracts\Translation\Loader;
use Psr\SimpleCache\CacheInterface;

class CachedLoader implements ClearableLoader
{
    /**
     * Create a new cached loader instance.
     *
     * @param Loader $loader The underlying loader
     * @param CacheInterface $cache The cache store
     * @param int $ttl Cache TTL in seconds
     * @param string $prefix Cache key prefix
     */
    public function __construct(
        protected Loader $loader,
        protected CacheInterface $cache,
        protected int $ttl = 3600,
        protected string $prefix = 'trans:'
    ) {}

    /**
     * {@inheritdoc}
     */
    public function load(string $locale, string $namespace): array
    {
        $cacheKey = $this->getCacheKey($locale, $namespace);

        $cached = $this->cache->get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        $translations = $this->loader->load($locale, $namespace);

        $this->cache->set($cacheKey, $translations, $this->ttl);

        return $translations;
    }

    /**
     * {@inheritdoc}
     */
    public function namespaces(string $locale): array
    {
        $cacheKey = $this->getNamespacesKey($locale);

        $cached = $this->cache->get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        $namespaces = $this->loader->namespaces($locale);

        $this->cache->set($cacheKey, $namespaces, $this->ttl);

        return $namespaces;
    }

    /**
     * {@inheritdoc}
     */
    public function addPath(string $path, ?string $namespace = null): void
    {
        $this->loader->addPath($path, $namespace);
    }

    /**
     * Flush cached translations: one group, one locale, or all of them.
     * Nothing else in the cache store is touched.
     *
     * PSR-16 cannot delete by prefix, so flushing a locale (or everything)
     * stores a new version that becomes part of the cache keys. The old entries
     * are no longer read and disappear when their TTL ends.
     *
     * @param string|null $locale
     * @param string|null $namespace Ignored without a locale
     * @return bool
     */
    public function flush(?string $locale = null, ?string $namespace = null): bool
    {
        // Otherwise the old texts would be written straight back to the cache
        $this->clearCache($locale, $locale === null ? null : $namespace);

        if ($locale !== null && $namespace !== null) {
            $this->cache->delete($this->getNamespacesKey($locale));

            return $this->cache->delete($this->getCacheKey($locale, $namespace));
        }

        // The version has to outlive every entry written before the flush.
        return $this->cache->set(
            $this->getVersionKey($locale),
            bin2hex(random_bytes(8)),
            $this->ttl > 0 ? $this->ttl + 60 : $this->ttl
        );
    }

    /**
     * Forget what the wrapped loader keeps in memory; the cache store is left alone.
     */
    public function clearCache(?string $locale = null, ?string $namespace = null): void
    {
        if ($this->loader instanceof ClearableLoader) {
            $this->loader->clearCache($locale, $namespace);
        }
    }

    /**
     * Get the underlying loader.
     */
    public function getLoader(): Loader
    {
        return $this->loader;
    }

    /**
     * Get the cache key for a locale/namespace combination.
     *
     * @param string $locale
     * @param string $namespace
     * @return string
     */
    protected function getCacheKey(string $locale, string $namespace): string
    {
        return $this->prefix . $locale . ':' . $namespace . $this->getVersionSuffix($locale);
    }

    /**
     * Get the cache key for the list of namespaces of a locale.
     */
    protected function getNamespacesKey(string $locale): string
    {
        return $this->prefix . 'namespaces:' . $locale . $this->getVersionSuffix($locale);
    }

    /**
     * Get the key holding the version of a locale, or of all translations.
     */
    protected function getVersionKey(?string $locale = null): string
    {
        return $this->prefix . 'version' . ($locale === null ? '' : ':' . $locale);
    }

    /**
     * Get the part of the cache keys that changes with every flush (empty until the first one).
     */
    protected function getVersionSuffix(string $locale): string
    {
        $suffix = '';

        foreach ($this->cache->getMultiple([$this->getVersionKey(), $this->getVersionKey($locale)], '') as $version) {
            $suffix .= ':' . $version;
        }

        return rtrim($suffix, ':');
    }
}
