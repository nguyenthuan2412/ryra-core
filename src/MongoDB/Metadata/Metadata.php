<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Metadata;

/**
 * Cached reflection metadata for a MongoDB model.
 */
final class Metadata
{
    public string $class;

    public string $collection;

    public ?string $connection = null;

    public string $primaryKey = '_id';

    /** @var array<string, array<string, mixed>> normalized schema field => rule */
    public array $schema = [];

    /** @var array<string, true> */
    public array $schemaSet = [];

    public bool $strict = true;

    /** @var list<array<string, mixed>> */
    public array $indexes = [];

    public bool $timestamps = false;

    public string $createdAt = 'created_at';

    public string $updatedAt = 'updated_at';

    /** @var list<string> */
    public array $fillable = [];

    /** @var array<string, true> */
    public array $fillableSet = [];

    /** @var list<string> */
    public array $guarded = [];

    /** @var array<string, true> */
    public array $guardedSet = [];

    /** @var list<string> */
    public array $hidden = [];

    /** @var array<string, true> */
    public array $hiddenSet = [];

    /** @var list<string> */
    public array $appends = [];

    /** @var array<string, string> attribute => method name */
    public array $accessors = [];

    /** @var array<string, string> attribute => method name */
    public array $mutators = [];
}
