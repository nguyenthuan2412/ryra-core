<?php

namespace Ryra\Core\Translation\Loader;

use Ryra\Core\Contracts\Translation\ClearableLoader;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\Translation\Exceptions\TranslationException;

class DatabaseLoader implements ClearableLoader
{
    /**
     * Loaded translations cache.
     *
     * @var array<string, array<string, array>>
     */
    protected array $loaded = [];

    /**
     * Create a new database loader instance.
     *
     * @param Connection $connection
     * @param string $table
     */
    public function __construct(
        protected Connection $connection,
        protected string $table = 'translations'
    ) {}

    /**
     * {@inheritdoc}
     */
    public function load(string $locale, string $namespace): array
    {
        // Return cached if available
        if (isset($this->loaded[$locale][$namespace])) {
            return $this->loaded[$locale][$namespace];
        }

        $this->ensureTableExists();

        $rows = $this->connection
            ->table($this->table)
            ->where('locale', $locale)
            ->where('namespace', $namespace)
            ->get();

        $translations = [];
        foreach ($rows as $row) {
            $translations[$row['key']] = $row['value'];
        }

        // Not remembered: there is no limit to the names that do not exist
        if ($translations === []) {
            return [];
        }

        return $this->loaded[$locale][$namespace] = $translations;
    }

    /**
     * {@inheritdoc}
     */
    public function namespaces(string $locale): array
    {
        $this->ensureTableExists();

        return $this->connection
            ->table($this->table)
            ->where('locale', $locale)
            ->distinct()
            ->pluck('namespace')
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function addPath(string $path, ?string $namespace = null): void
    {
        // Not applicable for database loader
    }

    /**
     * Set or update a translation in the database.
     *
     * @param string $locale
     * @param string $namespace
     * @param string $key
     * @param string $value
     * @return bool
     */
    public function set(string $locale, string $namespace, string $key, string $value): bool
    {
        $this->ensureTableExists();

        $this->connection
            ->table($this->table)
            ->upsert(
                ['locale' => $locale, 'namespace' => $namespace, 'key' => $key, 'value' => $value],
                ['locale', 'namespace', 'key'],
                ['value'],
            );

        // Invalidate cache
        unset($this->loaded[$locale][$namespace]);

        return true;
    }

    /**
     * Set multiple translations at once.
     *
     * @param string $locale
     * @param string $namespace
     * @param array<string, string> $translations
     * @return bool
     */
    public function setMany(string $locale, string $namespace, array $translations): bool
    {
        $this->ensureTableExists();

        $rows = [];

        foreach ($translations as $key => $value) {
            if (!is_scalar($value) && !$value instanceof \Stringable) {
                throw TranslationException::invalidValue((string) $key, $value);
            }

            $rows[] = ['locale' => $locale, 'namespace' => $namespace, 'key' => (string) $key, 'value' => $value];
        }

        if ($rows !== []) {
            // One statement per 500 rows instead of a select + write per key.
            $this->connection->transaction(function () use ($rows): void {
                foreach (array_chunk($rows, 500) as $chunk) {
                    $this->connection->table($this->table)->upsert($chunk, ['locale', 'namespace', 'key'], ['value']);
                }
            });
        }

        // Invalidate cache
        unset($this->loaded[$locale][$namespace]);

        return true;
    }
    /**
     * Delete a translation from the database.
     *
     * @param string $locale
     * @param string $namespace
     * @param string $key
     * @return bool
     */
    public function delete(string $locale, string $namespace, string $key): bool
    {
        $this->ensureTableExists();

        $result = (bool) $this->connection
            ->table($this->table)
            ->where('locale', $locale)
            ->where('namespace', $namespace)
            ->where('key', $key)
            ->delete();

        // Invalidate cache
        unset($this->loaded[$locale][$namespace]);

        return $result;
    }

    /**
     * Delete all translations for a namespace.
     *
     * @param string $locale
     * @param string $namespace
     * @return bool
     */
    public function deleteNamespace(string $locale, string $namespace): bool
    {
        $this->ensureTableExists();

        $result = (bool) $this->connection
            ->table($this->table)
            ->where('locale', $locale)
            ->where('namespace', $namespace)
            ->delete();

        // Invalidate cache
        unset($this->loaded[$locale][$namespace]);

        return $result;
    }

    /**
     * Import translations from array. Only texts are imported: nested arrays
     * and other values are skipped and not counted.
     *
     * @param string $locale
     * @param string $namespace
     * @param array<string, string> $translations
     * @param bool $overwrite Whether to overwrite existing translations
     * @return int Number of translations imported
     */
    public function import(string $locale, string $namespace, array $translations, bool $overwrite = false): int
    {
        $this->ensureTableExists();

        $rows = [];

        foreach ($translations as $key => $value) {
            if (is_string($value)) {
                $rows[(string) $key] = ['locale' => $locale, 'namespace' => $namespace, 'key' => (string) $key, 'value' => $value];
            }
        }

        if ($rows === []) {
            return 0;
        }

        $count = $this->connection->transaction(function () use ($rows, $overwrite, $locale, $namespace): int {
            if ($overwrite) {
                foreach (array_chunk(array_values($rows), 500) as $chunk) {
                    $this->connection->table($this->table)->upsert($chunk, ['locale', 'namespace', 'key'], ['value']);
                }

                return count($rows);
            }

            // Keep existing keys: count only the rows actually inserted.
            $existing = $this->connection->table($this->table)
                ->where('locale', $locale)
                ->where('namespace', $namespace)
                ->pluck('key')
                ->all();

            $new = array_values(array_diff_key($rows, array_flip(array_map('strval', $existing))));

            foreach (array_chunk($new, 500) as $chunk) {
                $this->connection->table($this->table)->insert($chunk);
            }

            return count($new);
        });

        // Invalidate cache
        unset($this->loaded[$locale][$namespace]);

        return $count;
    }
    /**
     * Clear the loaded translations cache.
     *
     * @param string|null $locale
     * @param string|null $namespace
     * @return void
     */
    public function clearCache(?string $locale = null, ?string $namespace = null): void
    {
        if ($locale === null) {
            $this->loaded = [];
            return;
        }

        if ($namespace === null) {
            unset($this->loaded[$locale]);
            return;
        }

        unset($this->loaded[$locale][$namespace]);
    }

    /**
     * Ensure the translations table exists (once per worker).
     */
    protected function ensureTableExists(): void
    {
        PortableTable::ensure($this->connection, $this->table, [
            'id' => 'id',
            'locale' => 'string:10',
            'namespace' => 'string:100',
            'key' => 'string:255',
            'value' => 'text',
            'created_at' => 'timestamp|nullable',
            'updated_at' => 'timestamp|nullable',
        ], unique: [['locale', 'namespace', 'key']], indexes: [['locale', 'namespace']]);
    }
}
