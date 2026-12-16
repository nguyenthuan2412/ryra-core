<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Metadata;

use InvalidArgumentException;
use ReflectionClass;
use WeakMap;
use Ryra\Core\Contracts\Event\EventDispatcher;
use Ryra\Core\Database\Attributes\Accessor;
use Ryra\Core\Database\Attributes\Appends;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Event;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Guarded;
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Mutator;
use Ryra\Core\Database\Attributes\PrimaryKey;
use Ryra\Core\Database\Attributes\SoftDeletes;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Casts\AsArray;
use Ryra\Core\Database\Casts\AsBoolean;
use Ryra\Core\Database\Casts\AsDateTime;
use Ryra\Core\Database\Casts\AsFloat;
use Ryra\Core\Database\Casts\AsInteger;
use Ryra\Core\Database\Casts\AsObject;
use Ryra\Core\Database\Casts\AsString;
use Ryra\Core\Database\Casts\CastsAttributes;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Support\Str;

/**
 * Process-local metadata cache.
 *
 * A single reflection pass per class produces a Metadata object which is then
 * reused for the lifetime of the request/worker. No attributes are reflected at
 * query time.
 */
final class MetadataCache
{
    /** @var array<class-string, Metadata> */
    private static array $cache = [];

    /**
     * Model events already wired on each dispatcher, keyed by the dispatcher
     * object itself (not spl_object_id, which PHP reuses after GC).
     *
     * @var WeakMap<EventDispatcher, array<string, true>>|null "class|event" => registered
     */
    private static ?WeakMap $registeredEvents = null;

    /**
     * @param class-string $class
     */
    public static function get(string $class): Metadata
    {
        return self::$cache[$class] ??= self::build($class);
    }

    public static function flush(): void
    {
        // Registered listeners stay valid: they resolve the handler methods
        // from the (rebuilt) metadata at dispatch time.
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

        self::applyTable($ref, $meta);
        self::applyPrimaryKey($ref, $meta);
        self::applyTimestamps($ref, $meta);
        self::applySoftDeletes($ref, $meta);
        self::applyCasts($ref, $meta);
        self::applyMassAssignment($ref, $meta);
        self::applySerialization($ref, $meta);
        self::applyAccessorsAndMutators($ref, $meta);
        self::applyEvents($ref, $meta);

        // Pre-compute hash sets so hot paths use isset() instead of in_array().
        $meta->hiddenSet = array_fill_keys($meta->hidden, true);
        $meta->fillableSet = array_fill_keys($meta->fillable, true);
        $meta->guardedSet = array_fill_keys($meta->guarded, true);

        return $meta;
    }

    private static function applyTable(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getAttributes(Table::class) as $attribute) {
            /** @var Table $table */
            $table = $attribute->newInstance();
            $meta->table = $table->name;
            $meta->connection = $table->connection;

            return;
        }

        $meta->table = Str::tableize($meta->class);
    }

    private static function applyPrimaryKey(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getAttributes(PrimaryKey::class) as $attribute) {
            /** @var PrimaryKey $key */
            $key = $attribute->newInstance();
            $meta->primaryKey = $key->column;
            $meta->incrementing = $key->incrementing;

            return;
        }
    }

    private static function applyTimestamps(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getAttributes(Timestamps::class) as $attribute) {
            /** @var Timestamps $timestamps */
            $timestamps = $attribute->newInstance();
            $meta->timestamps = true;
            $meta->createdAt = $timestamps->createdAt;
            $meta->updatedAt = $timestamps->updatedAt;

            return;
        }
    }

    private static function applySoftDeletes(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getAttributes(SoftDeletes::class) as $attribute) {
            /** @var SoftDeletes $softDeletes */
            $softDeletes = $attribute->newInstance();
            $meta->softDeletes = true;
            $meta->deletedAt = $softDeletes->column;

            return;
        }
    }

    private static function applyCasts(ReflectionClass $ref, Metadata $meta): void
    {
        foreach ($ref->getAttributes(Casts::class) as $attribute) {
            /** @var Casts $casts */
            $casts = $attribute->newInstance();

            foreach ($casts->map as $attributeName => $cast) {
                $meta->casts[$attributeName] = self::validateCast($ref->getName(), (string) $attributeName, $cast);
            }
        }
    }

    /**
     * Legacy string names ('int', 'json', ...) are rejected so every cast is a
     * class reference the IDE can complete.
     */
    private const LEGACY_CASTS = [
        'int' => AsInteger::class,
        'integer' => AsInteger::class,
        'float' => AsFloat::class,
        'double' => AsFloat::class,
        'real' => AsFloat::class,
        'string' => AsString::class,
        'bool' => AsBoolean::class,
        'boolean' => AsBoolean::class,
        'array' => AsArray::class,
        'json' => AsArray::class,
        'object' => AsObject::class,
        'datetime' => AsDateTime::class,
        'date' => AsDateTime::class,
    ];

    private static function validateCast(string $model, string $attribute, mixed $cast): string
    {
        if (is_string($cast) && (enum_exists($cast) || is_subclass_of($cast, CastsAttributes::class))) {
            return $cast;
        }

        $shown = is_string($cast) ? "'".$cast."'" : get_debug_type($cast);
        $hint = is_string($cast) && isset(self::LEGACY_CASTS[strtolower($cast)])
            ? ' Use '.self::shortName(self::LEGACY_CASTS[strtolower($cast)]).'::class instead.'
            : ' A cast must be a class implementing CastsAttributes (e.g. AsInteger::class) or an enum class.';

        throw new InvalidArgumentException(
            'Invalid cast '.$shown.' for '.$model.'::$'.$attribute.'.'.$hint
        );
    }

    private static function shortName(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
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

    private static function applyEvents(ReflectionClass $ref, Metadata $meta): void
    {
        // 1. Events explicitly declared with #[Event] always win.
        foreach ($ref->getMethods() as $method) {
            // Event listeners are invoked from this class' scope, so only
            // public methods can safely be called on the model instance.
            if (!$method->isPublic()) {
                continue;
            }

            foreach ($method->getAttributes(Event::class) as $attribute) {
                /** @var Event $event */
                $event = $attribute->newInstance();
                $meta->events[$event->event][] = $method->getName();
            }
        }

        // 2. Legacy on{Event} hooks become listeners only when the event has
        // no #[Event] declaration. Resolving this here means fireModelEvent()
        // never has to check hooks at runtime.
        foreach ($ref->getMethods() as $method) {
            if (!$method->isPublic()) {
                continue;
            }

            $name = $method->getName();

            if (!\str_starts_with($name, 'on') || !isset($name[2]) || !\ctype_upper($name[2])) {
                continue;
            }

            $event = \lcfirst(\substr($name, 2));

            if (isset($meta->events[$event])) {
                continue;
            }

            $meta->events[$event][] = $name;
        }

        self::registerEvents($meta);
    }

    /**
     * Register the model-declared #[Event] methods on the given dispatcher.
     *
     * One listener is added per (dispatcher, model class, event). The listener
     * looks the handler methods up in the current metadata when it fires, so
     * flushing/rebuilding metadata never requires removing listeners (and
     * never touches listeners registered by user code).
     */
    public static function registerEvents(Metadata $meta, ?EventDispatcher $dispatcher = null): void
    {
        if ($meta->events === []) {
            return;
        }

        $dispatcher ??= Model::getEventDispatcher();

        if ($dispatcher === null) {
            return;
        }

        self::$registeredEvents ??= new WeakMap();

        $registered = self::$registeredEvents[$dispatcher] ?? [];
        $class = $meta->class;

        foreach (\array_keys($meta->events) as $event) {
            $key = $class.'|'.$event;

            if (isset($registered[$key])) {
                continue;
            }

            $dispatcher->listen(
                $class::eventName($event),
                static function (object $model) use ($class, $event): void {
                    foreach (self::get($class)->events[$event] ?? [] as $methodName) {
                        if (\method_exists($model, $methodName)) {
                            $model->{$methodName}();
                        }
                    }
                },
            );

            $registered[$key] = true;
        }

        self::$registeredEvents[$dispatcher] = $registered;
    }

    /**
     * Re-register every cached model metadata on the given dispatcher.
     */
    public static function registerAll(EventDispatcher $dispatcher): void
    {
        foreach (self::$cache as $meta) {
            self::registerEvents($meta, $dispatcher);
        }
    }
}
