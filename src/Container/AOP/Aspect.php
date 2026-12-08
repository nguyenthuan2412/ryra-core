<?php

namespace Ryra\Core\Container\AOP;

use Attribute;

/**
 * Declare an aspect and its cut points.
 *
 *   #[Aspect(classes: [UserService::class . '::find*'], attributes: [Cacheable::class], priority: 10)]
 *   class CacheAspect implements AroundInterface { ... }
 *
 * classes: pattern "Class", "Class::method", supports wildcard "*" in both parts
 *          (e.g. "App\Service\*", "App\Service\UserService::get*"). Does not distinguish between flowers.
 * attributes: any method that attaches one of these attributes will be cut.
 * priority: greater than runs first (outer).
 */
#[Attribute(Attribute::TARGET_CLASS)]
class Aspect
{
    /**
     * @param string[] $classes
     * @param class-string[] $attributes
     */
    public function __construct(
        public array $classes = [],
        public array $attributes = [],
        public int $priority = 0,
    ) {}
}
