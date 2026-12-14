<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Metadata;

/**
 * Description of a model class.
 *
 * Reflection is performed only once per class (see MetadataCache), then every
 * query / hydration reads plain arrays here. Membership checks use hash sets
 * (hiddenSet/fillableSet/guardedSet) instead of in_array() scans so serializing
 * and mass-assigning large row sets stays O(1) per attribute.
 */
final class Metadata
{
    public string $class;

    public string $table;

    public ?string $connection = null;

    public string $primaryKey = 'id';

    public bool $incrementing = true;

    public string $keyType = 'int';

    /** @var array<string, string> attribute => cast type */
    public array $casts = [];

    /** @var list<string> */
    public array $fillable = [];

    /** @var list<string> */
    public array $guarded = [];

    /** @var list<string> */
    public array $hidden = [];

    /** @var array<string, true> */
    public array $hiddenSet = [];

    /** @var array<string, true> */
    public array $fillableSet = [];

    /** @var array<string, true> */
    public array $guardedSet = [];

    /** @var list<string> */
    public array $appends = [];

    public bool $timestamps = false;

    public string $createdAt = 'created_at';

    public string $updatedAt = 'updated_at';

    public bool $softDeletes = false;

    public string $deletedAt = 'deleted_at';

    /** @var array<string, string> attribute => method name */
    public array $accessors = [];

    /** @var array<string, string> attribute => method name */
    public array $mutators = [];

    /** @var array<string, list<string>> event => method names */
    public array $events = [];
}
