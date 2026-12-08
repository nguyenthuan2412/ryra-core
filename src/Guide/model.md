# Create Model

## Basic structure
```php
<?php

namespace Ryra\Modules\{ModuleName}\Models;

use Ryra\Core\Database\Model\Model;

class Customer extends Model
{
    protected string $table = 'customers';

    protected string $primaryKey = 'id';
    
    protected bool $incrementing = false;
    
    protected array $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
        'price' => 'float',
    ];

    protected array $hidden = [
        'password',
        'remember_token',
    ];
}
```

## Relationships
```php
// BelongsTo (belongs to)
public function user(): BelongsTo
{
    return $this->belongsTo(User::class, 'user_id');
}

// HasMany (has many)
public function bookings(): HasMany
{
    return $this->hasMany(Booking::class, 'customer_id');
}

// HasOne (has one)
public function profile(): HasOne
{
    return $this->hasOne(Profile::class, 'customer_id');
}
```

## Accessor & Mutator
```php
use Ryra\Core\Database\Model\Attributes\Mutator;
use Ryra\Core\Database\Model\Attributes\Accessor;

// Mutator (transform value before saving)
#[Mutator]
protected function hashPassword(string $value): string
{
    return Hash::make($value);
}

// Accessor (transforms value after reading it out)
#[Accessor]
protected function fullName(): string
{
    return $this->first_name . ' ' . $this->last_name;
}
```

## Soft Delete
```php
use Ryra\Core\Database\Model\Traits\SoftDeletes;

class Customer extends Model
{
    use SoftDeletes;
    // ...
}
```

## Remember
- Inherit `Ryra\Core\Database\Model\Model`
- Snowflake ID does not increase automatically, so set `$incrementing = false`
- Supports attributes `#[Mutator]`, `#[Event]`, `#[Accessor]`
- Soft delete with trait `SoftDeletes`
