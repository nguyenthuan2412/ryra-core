<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Metadata;

use ReflectionClass;
use ReflectionProperty;
use Ryra\Core\Database\Attributes\Accessor;
use Ryra\Core\Database\Attributes\Appends;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Guarded;
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Mutator;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Support\Str;
use Ryra\Core\MongoDB\Attributes\Collection as CollectionAttribute;
use Ryra\Core\MongoDB\Attributes\Indexes;
use Ryra\Core\MongoDB\Attributes\Schema as SchemaAttribute;
use Ryra\Core\MongoDB\Schema\Schema as SchemaHelper;

/**
 * Process-local metadata cache for MongoDB models. Reflection runs once per
 * class; query/write paths read plain arrays only.
 */
final class MetadataCache
{
    /** @var array<class-string, Metadata> */
    private static array $cache = [];

    /**
     * @param class-string $class
     */
    public static function get(string $class): Metadata
    {
        return self::$cache[$class] ??= self::build($class);
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * @param class-string $class
     */
    private static function build(string $class): Metadata
    {
        $meta = new Metadata();
        $meta->class = $class;
        $ref = new ReflectionClass($class);

        self::applyCollection($ref, $meta);
        self::applySchema($ref, $meta);
        self::applyIndexes($ref, $meta);
        self::applyMassAssignment($ref, $meta);
        self::applySerialization($ref, $meta);
        self::applyAccessorsAndMutators($ref, $meta);

        $meta->schemaSet = array_fill_keys(array_keys($meta->schema), true);

        return $meta;
    }

    private static function applyCollection(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getAttributes(CollectionAttribute::class) as $attribute) {
            /** @var CollectionAttribute $collection */
            $collection = $attribute->newInstance();
            $meta->collection = $collection->name;
            $meta->connection = $collection->connection;

            return;
        }

        // Backwards-friendly with the SQL model attribute (#[Table('users')]).
        foreach ($ref->getAttributes(Table::class) as $attribute) {
            /** @var Table $table */
            $table = $attribute->newInstance();
            $meta->collection = $table->name;
            $meta->connection = $table->connection;

            return;
        }

        $meta->collection = Str::tableize($meta->class);
    }

    private static function applySchema(ReflectionClass $ref, Metadata $meta): void
    {
        $definition = null;

        foreach ($ref->getAttributes(SchemaAttribute::class) as $attribute) {
            /** @var SchemaAttribute $schema */
            $schema = $attribute->newInstance();
            $definition = $schema->definition;
            $meta->strict = $schema->strict;

            break;
        }

        if ($ref->hasProperty('schema')) {
            $property = $ref->getProperty('schema');

            if ($property instanceof ReflectionProperty && $property->isStatic()) {
                $property->setAccessible(true);
                $value = $property->getValue();

                if (is_array($value) && $value !== []) {
                    $definition = array_merge($definition ?? [], $value);
                }
            }
        }

        // A static schema() method is useful when rules need closures
        // (for example custom validators or default value factories), which
        // cannot be expressed inside PHP attribute arguments.
        if ($ref->hasMethod('schema')) {
            $method = $ref->getMethod('schema');

            if ($method->isStatic()) {
                $method->setAccessible(true);
                $value = $method->invoke(null);

                if (is_array($value) && $value !== []) {
                    $definition = array_merge($definition ?? [], $value);
                }
            }
        }

        $schema = SchemaHelper::normalizeDefinition($definition ?? []);

        // Mongoose adds _id automatically.
        if (!isset($schema['_id'])) {
            $schema['_id'] = ['type' => 'objectId'];
        }

        // Timestamps are implicit schema paths when #[Timestamps] is enabled.
        foreach ($ref->getAttributes(Timestamps::class) as $attribute) {
            /** @var Timestamps $timestamps */
            $timestamps = $attribute->newInstance();
            $meta->timestamps = true;
            $meta->createdAt = $timestamps->createdAt;
            $meta->updatedAt = $timestamps->updatedAt;

            foreach ([$timestamps->createdAt, $timestamps->updatedAt] as $dateField) {
                if (!isset($schema[$dateField])) {
                    $schema[$dateField] = ['type' => 'date'];
                }
            }

            break;
        }

        $meta->schema = $schema;
    }

    private static function applyIndexes(ReflectionClass $ref, Metadata $meta): void
    {
        $indexes = [];

        foreach ($ref->getAttributes(Indexes::class) as $attribute) {
            /** @var Indexes $definition */
            $definition = $attribute->newInstance();
            $indexes = array_merge($indexes, $definition->indexes);
        }

        $meta->indexes = $indexes;
    }

    private static function applyMassAssignment(ReflectionClass $ref, Metadata $meta): void
    {
        $fillable = [];

        foreach ($ref->getAttributes(Fillable::class) as $attribute) {
            /** @var Fillable $definition */
            $definition = $attribute->newInstance();
            $fillable = array_merge($fillable, $definition->columns);
        }

        if ($fillable !== []) {
            $meta->fillable = array_values(array_unique($fillable));
            $meta->fillableSet = array_fill_keys($meta->fillable, true);
            $meta->guarded = [];
        }

        $guarded = [];

        foreach ($ref->getAttributes(Guarded::class) as $attribute) {
            /** @var Guarded $definition */
            $definition = $attribute->newInstance();
            $guarded = array_merge($guarded, $definition->columns);
        }

        if ($guarded !== []) {
            $meta->guarded = array_values(array_unique($guarded));
            $meta->guardedSet = array_fill_keys($meta->guarded, true);
        }
    }

    private static function applySerialization(ReflectionClass $ref, Metadata $meta): void
    {
        $hidden = [];

        foreach ($ref->getAttributes(Hidden::class) as $attribute) {
            /** @var Hidden $definition */
            $definition = $attribute->newInstance();
            $hidden = array_merge($hidden, $definition->columns);
        }

        $meta->hidden = array_values(array_unique($hidden));
        $meta->hiddenSet = array_fill_keys($meta->hidden, true);

        $appends = [];

        foreach ($ref->getAttributes(Appends::class) as $attribute) {
            /** @var Appends $definition */
            $definition = $attribute->newInstance();
            $appends = array_merge($appends, $definition->attributes);
        }

        $meta->appends = array_values(array_unique($appends));
    }

    private static function applyAccessorsAndMutators(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getMethods() as $method) {
            foreach ($method->getAttributes(Accessor::class) as $attribute) {
                /** @var Accessor $accessor */
                $accessor = $attribute->newInstance();
                $meta->accessors[$accessor->attribute] = $method->getName();
            }

            foreach ($method->getAttributes(Mutator::class) as $attribute) {
                /** @var Mutator $mutator */
                $mutator = $attribute->newInstance();
                $meta->mutators[$mutator->attribute] = $method->getName();
            }
        }
    }
}
