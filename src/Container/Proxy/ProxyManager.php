<?php

namespace Ryra\Core\Container\Proxy;

/**
 * Returns the (loaded) proxy class name for a class, generating a file if it does not exist.
 *
 * The results are cached in RAM by the worker: only the first time a class is encountered will Reflection be used
 * and read the file, next time just look up the array.
 */
class ProxyManager
{
    /**
     * @var array<string, string|false> class => FQCN proxy, or false if the class does not use a proxy.
     */
    private array $cache = [];

    public function __construct(
        private ProxyFileLocator $locator,
        private ProxyGenerator $generator = new ProxyGenerator(),
    ) {}

    public static function create(string $proxyFolder): static
    {
        return new static(new ProxyFileLocator($proxyFolder));
    }

    /**
     * FQCN of the proxy, or null if the class must take the Reflection route.
     */
    public function proxyFor(string $class): ?string
    {
        if (!isset($this->cache[$class])) {
            $this->cache[$class] = $this->load($class) ?? false;
        }

        return $this->cache[$class] ?: null;
    }

    /**
     * Clear cache in RAM (proxy file remains).
     */
    public function flush(): void
    {
        $this->cache = [];
    }

    private function load(string $class): ?string
    {
        try {
            $reflection = new \ReflectionClass($class);
        } catch (\ReflectionException) {
            return null;
        }

        if ($reflection->isAnonymous() || $reflection->isInternal()) {
            return null;
        }

        $proxyClassName = $this->locator->getProxyClassName($reflection);
        $fqcn = ProxyFileLocator::NAMESPACE . '\\' . $proxyClassName;
        if (\class_exists($fqcn, false)) {
            return $fqcn;
        }

        $file = $this->locator->getProxyFile($proxyClassName);
        if (!\is_file($file) && !$this->write($reflection, $proxyClassName, $file)) {
            return null;
        }

        require_once $file;

        return \class_exists($fqcn, false) ? $fqcn : null;
    }

    private function write(\ReflectionClass $reflection, string $proxyClassName, string $file): bool
    {
        $code = $this->generator->generate($reflection, $proxyClassName);
        if ($code === null) {
            return false;
        }

        return $this->locator->write($file, $code, $this->locator->getProxyFilePattern($reflection->getName()));
    }
}
