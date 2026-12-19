<?php

namespace Ryra\Core\ValidatedDTO;

use Ryra\Core\ValidatedDTO\Rules\Bail;
use Ryra\Core\ValidatedDTO\Rules\IsList;
use Ryra\Core\ValidatedDTO\Rules\IsMap;
use Ryra\Core\ValidatedDTO\Rules\IsOptional;
use Ryra\Core\ValidatedDTO\Rules\IsRequiredWhen;

class Property
{
    protected bool $hasNullable;

    protected bool $hasBail;

    protected array $rules = [];

    /** Rules needed for every value, resolved once instead of being looked up each time. */
    public private(set) ?IsMap $mapRule = null;

    public private(set) ?IsList $listRule = null;

    public private(set) ?IsRequiredWhen $requiredWhenRule = null;

    public function __construct(
        public readonly string $name,
        array $rules = []
    ) {
        $this->setRules($rules);
    }

    public function hasNullable(): bool
    {
        return $this->hasNullable;
    }

    public function hasBail(): bool
    {
        return $this->hasBail;
    }

    public function hasRule(string $rule): bool
    {
        return isset($this->rules[$rule]);
    }

    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * @param class-string<T> $rule
     * @return T|null
     */
    public function getRule(string $rule): ?Rule
    {
        return $this->rules[$rule] ?? null;
    }

    /**
     * @param Rule[] $rules Keys are ignored, a repeatable rule (`Transform`) can be given many times
     */
    public function setRules(array $rules): void
    {
        $this->hasNullable = false;
        $this->hasBail = false;
        $this->rules = [];

        foreach ($rules as $rule) {
            if ($rule instanceof IsOptional) {
                $this->hasNullable = true;
            } elseif ($rule instanceof Bail) {
                $this->hasBail = true;
            } elseif (isset($this->rules[$rule::class])) {
                $this->rules[] = $rule;
            } else {
                $this->rules[$rule::class] = $rule;
            }
        }

        $this->mapRule = $this->rules[IsMap::class] ?? null;
        $this->listRule = $this->rules[IsList::class] ?? null;
        $this->requiredWhenRule = $this->rules[IsRequiredWhen::class] ?? null;
    }
}
