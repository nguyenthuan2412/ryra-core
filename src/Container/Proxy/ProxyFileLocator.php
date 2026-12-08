<?php

namespace Ryra\Core\Container\Proxy;

/**
 * Decide on the class name/proxy file path for a class.
 *
 * The file name consists of 2 hash parts:
 *  - hash class name: to find and delete old proxies of the same class.
 *  - version hash: changes when the file of the class, parent class or trait is modified (according to filemtime),
 *    or when ProxyGenerator::VERSION changes. Thanks to that, editing the code will automatically generate a new proxy.
 */
class ProxyFileLocator
{
    public const NAMESPACE = 'Ryra\\Runtime\\Proxy';

    public function __construct(private string $proxyFolder) {}

    public function getProxyFolder(): string
    {
        return $this->proxyFolder;
    }

    /**
     * @param string $prefix Distinguish proxy type (P = factory, A = AOP).
     * @param string $extra Data added to the version hash (e.g. aspect configuration).
     */
    public function getProxyClassName(\ReflectionClass $class, string $prefix = 'P', string $extra = ''): string
    {
        return $prefix . '_' . $this->classHash($class->getName()) . '_' . $this->versionHash($class, $extra);
    }

    public function getProxyFile(string $proxyClassName): string
    {
        return $this->proxyFolder . DIRECTORY_SEPARATOR . $proxyClassName . '.php';
    }

    /**
     * Pattern glob of all proxies (all versions) belonging to this class.
     */
    public function getProxyFilePattern(string $class, string $prefix = 'P'): string
    {
        return $this->proxyFolder . DIRECTORY_SEPARATOR . $prefix . '_' . $this->classHash($class) . '_*.php';
    }

    /**
     * Write proxy file: delete old versions matching $oldPattern, write to a temporary file and rename
     * so that multiple workers can generate the same proxy without reading a badly recorded file.
     */
    public function write(string $file, string $code, string $oldPattern): bool
    {
        $folder = $this->proxyFolder;
        if (!\is_dir($folder) && !@\mkdir($folder, 0755, true) && !\is_dir($folder)) {
            return false;
        }

        foreach (\glob($oldPattern) ?: [] as $old) {
            if ($old !== $file) {
                // Multiple processes starting at the same time (server + workers) clean up the old proxy: the file may have been corrupted
                // another process deletes. The core's error handler throws errors even when there is "@" -> must be caught separately.
                try {
                    @\unlink($old);
                } catch (\ErrorException) {
                }
            }
        }

        $tmp = $file . '.' . \getmypid() . '.' . \bin2hex(\random_bytes(4)) . '.tmp';
        if (@\file_put_contents($tmp, $code) === false) {
            return false;
        }
        if (!@\rename($tmp, $file)) {
            @\unlink($tmp);
            return \is_file($file);
        }

        return true;
    }

    private function classHash(string $class): string
    {
        return \substr(\hash('xxh128', $class), 0, 16);
    }

    private function versionHash(\ReflectionClass $class, string $extra = ''): string
    {
        $parts = [ProxyGenerator::VERSION, $extra];
        foreach ($this->sourceFiles($class) as $file) {
            $parts[] = $file . ':' . (@\filemtime($file) ?: 0);
        }

        return \substr(\hash('xxh128', \implode('|', $parts)), 0, 16);
    }

    /**
     * The source file of the class, parent classes and all traits (including nested traits).
     *
     * @return string[]
     */
    private function sourceFiles(\ReflectionClass $class): array
    {
        $files = [];
        $stack = [$class];
        while ($stack) {
            $current = \array_pop($stack);
            if ($current->getFileName()) {
                $files[$current->getFileName()] = true;
            }
            foreach ($current->getTraits() as $trait) {
                $stack[] = $trait;
            }
            if ($parent = $current->getParentClass()) {
                $stack[] = $parent;
            }
        }

        return \array_keys($files);
    }
}
