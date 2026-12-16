<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\Str;

/**
 * Many-to-many relation.
 *
 * The member rows carry a `pivot` array (see Model::$pivot) populated from the
 * aliased pivot columns so you can read e.g. $post->pivot['created_at'].
 */
final class BelongsToMany extends Relation
{
    private string $pivotTable;

    private string $foreignPivotKey;

    private string $relatedPivotKey;

    private string $relatedKey;

    private string $relatedTable;

    /** @var list<string> */
    private array $pivotColumns = [];

    private ?string $morphType = null;

    private ?string $morphClass = null;

    public function __construct(
        Builder $query,
        Model $parent,
        string $pivotTable,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $morphType = null,
        ?string $morphClass = null,
    ) {
        parent::__construct($query, $parent, $foreignPivotKey, $parentKey);

        $this->pivotTable = $pivotTable;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->relatedKey = $relatedKey;
        $this->morphType = $morphType;
        $this->morphClass = $morphClass;
        $this->relatedTable = $query->getModel()?->getTable() ?? (string) $query->table;

        $this->addConstraints();
    }

    private function addConstraints(): void
    {
        $this->query
            ->select($this->relatedTable.'.*')
            ->addSelect($this->pivotTable.'.'.$this->foreignPivotKey.' as pivot_'.$this->foreignPivotKey)
            ->addSelect($this->pivotTable.'.'.$this->relatedPivotKey.' as pivot_'.$this->relatedPivotKey)
            ->join(
                $this->pivotTable,
                $this->pivotTable.'.'.$this->relatedPivotKey,
                '=',
                $this->relatedTable.'.'.$this->relatedKey,
            );

        if ($this->morphType !== null) {
            $this->query->where($this->pivotTable.'.'.$this->morphType, '=', $this->morphClass);
        }
    }

    public function getPivotTable(): string
    {
        return $this->pivotTable;
    }

    public function getForeignPivotKey(): string
    {
        return $this->foreignPivotKey;
    }

    public function getRelatedPivotKey(): string
    {
        return $this->relatedPivotKey;
    }

    public function getParentKey(): string
    {
        return $this->localKey;
    }

    public function getRelatedKey(): string
    {
        return $this->relatedKey;
    }

    public function withPivot(string ...$columns): static
    {
        foreach ($columns as $column) {
            if (in_array($column, $this->pivotColumns, true)) {
                continue;
            }

            $this->pivotColumns[] = $column;
            $this->query->addSelect($this->pivotTable.'.'.$column.' as pivot_'.$column);
        }

        return $this;
    }

    public function getResults(Model $parent): Collection
    {
        $value = $parent->getAttribute(Str::unqualify($this->localKey));

        if ($value === null) {
            return new Collection();
        }

        return $this->hydratePivot(
            $this->query->where($this->pivotTable.'.'.$this->foreignPivotKey, '=', $value)->get()
        );
    }

    public function addEagerConstraints(array $models): void
    {
        $this->query->whereIn($this->pivotTable.'.'.$this->foreignPivotKey, $this->getKeys($models));
    }

    public function getEager(): Collection
    {
        return $this->hydratePivot($this->query->get());
    }

    public function match(array $models, Collection $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $key = $result->pivot[$this->foreignPivotKey] ?? null;

            if ($key !== null) {
                $dictionary[$key][] = $result;
            }
        }

        $parentKey = Str::unqualify($this->localKey);

        foreach ($models as $model) {
            $model->setRelation(
                $relation,
                new Collection($dictionary[$model->getAttribute($parentKey)] ?? []),
            );
        }
    }

    /**
     * Move `pivot_*` aliased columns out of the attribute array.
     */
    private function hydratePivot(Collection $results): Collection
    {
        foreach ($results as $result) {
            if (!$result instanceof Model) {
                continue;
            }

            $attributes = $result->getAttributes();
            $pivot = [];

            foreach ($attributes as $key => $value) {
                if (str_starts_with($key, 'pivot_')) {
                    $pivot[substr($key, 6)] = $value;
                    unset($attributes[$key]);
                }
            }

            if ($pivot !== []) {
                $result->setRawAttributes($attributes, true);
                $result->pivot = $pivot;
            }
        }

        return $results;
    }

    /**
     * Attach related ids (with optional pivot attributes).
     *
     * $relation->attach(3);
     * $relation->attach([3, 4]);
     * $relation->attach([3 => ['role' => 'admin']]);
     */
    public function attach(mixed $ids, array $attributes = []): void
    {
        $parentId = $this->parent->getAttribute(Str::unqualify($this->localKey));
        $records = [];
        $morph = $this->morphType !== null ? [$this->morphType => $this->morphClass] : [];

        if (is_array($ids)) {
            foreach ($ids as $key => $value) {
                if (is_array($value)) {
                    // Associative form: key is the related id, value is pivot data.
                    $records[] = array_merge($value, $morph, [
                        $this->foreignPivotKey => $parentId,
                        $this->relatedPivotKey => $key,
                    ]);
                } else {
                    // List form: value is the related id.
                    $records[] = array_merge($attributes, $morph, [
                        $this->foreignPivotKey => $parentId,
                        $this->relatedPivotKey => $value,
                    ]);
                }
            }
        } else {
            $records[] = array_merge($attributes, $morph, [
                $this->foreignPivotKey => $parentId,
                $this->relatedPivotKey => $ids,
            ]);
        }

        $this->query->getConnection()->table($this->pivotTable)->insert($records);
    }

    public function detach(mixed $ids = null): int
    {
        $query = $this->newPivotQuery();

        if ($ids !== null) {
            $query->whereIn($this->relatedPivotKey, is_array($ids) ? $ids : [$ids]);
        }

        return $query->delete();
    }

    private function newPivotQuery(): Builder
    {
        $query = $this->query->getConnection()->table($this->pivotTable)
            ->where($this->foreignPivotKey, '=', $this->parent->getAttribute(Str::unqualify($this->localKey)));

        if ($this->morphType !== null) {
            $query->where($this->morphType, '=', $this->morphClass);
        }

        return $query;
    }

    /**
     * @param array<int|string, mixed> $ids
     *
     * @return array{attached: list<mixed>, detached: list<mixed>, updated: list<mixed>}
     */
    public function sync(array $ids): array
    {
        $desired = [];

        foreach ($ids as $key => $value) {
            if (is_int($key)) {
                $desired[(string) $value] = [];
            } else {
                $desired[(string) $key] = is_array($value) ? $value : [];
            }
        }

        $current = $this->newPivotQuery()->pluck($this->relatedPivotKey)->all();

        $current = array_map(static fn (mixed $value): string => (string) $value, $current);

        $detach = array_values(array_diff($current, array_keys($desired)));
        $attach = array_values(array_diff(array_keys($desired), $current));

        if ($detach !== []) {
            $this->detach($detach);
        }

        if ($attach !== []) {
            $records = [];

            foreach ($attach as $id) {
                $records[$id] = $desired[$id] ?? [];
            }

            $this->attach($records);
        }

        return [
            'attached' => $attach,
            'detached' => $detach,
            'updated' => [],
        ];
    }
}
