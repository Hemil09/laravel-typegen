<?php

namespace Hemilrajput\TypeGen\Relations;

use Hemilrajput\TypeGen\Mappers\CastTypeMapper;
use Hemilrajput\TypeGen\Support\TypeMapperHelper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** @internal */
class RelationResolver
{
    public function __construct(
        protected RelationDetector $detector,
        protected ?CastTypeMapper $mapper = null,
    ) {
        $this->mapper ??= new CastTypeMapper;
    }

    /**
     * @return array{
     *     kind: 'collection'|'single'|'morph_to'|'unknown',
     *     related: ?string,        // FQCN of related model, null if unresolvable
     *     morph_types: ?array,     // FQCN array for MorphTo when morphMap is registered
     *     nullable: bool,
     *     pivot: ?array{accessor: string, columns: array<string, string>},
     *     error: ?string,
     * }
     */
    public function resolve(string $modelClass, string $methodName): array
    {
        $detected = $this->detector->detect($modelClass, $methodName);

        try {
            /** @var Model $instance */
            $instance = new $modelClass;
            /** @var mixed $relation */
            $relation = Relation::noConstraints(fn () => $instance->{$methodName}());
        } catch (Throwable $e) {
            return [
                'kind' => $detected['kind'],
                'related' => null,
                'morph_types' => null,
                'nullable' => true,
                'pivot' => null,
                'error' => "Failed to instantiate relation {$modelClass}::{$methodName}: {$e->getMessage()}",
            ];
        }

        if ($detected['kind'] === 'unknown') {
            if ($relation instanceof Relation) {
                $detected = $this->detector->detectFromClass($relation::class);
            }

            if ($detected['kind'] === 'unknown') {
                return [
                    'kind' => 'unknown',
                    'related' => null,
                    'morph_types' => null,
                    'nullable' => true,
                    'pivot' => null,
                    'error' => "Method {$modelClass}::{$methodName} did not return a recognized Eloquent relation type.",
                ];
            }
        }

        // MorphTo — related class is dynamic, read morph map
        if ($detected['kind'] === 'morph_to' && $relation instanceof MorphTo) {
            $morphMap = Relation::morphMap();
            $morphTypes = empty($morphMap) ? null : array_values($morphMap);

            return [
                'kind' => 'morph_to',
                'related' => null,
                'morph_types' => $morphTypes,
                'nullable' => true,
                'pivot' => null,
                'error' => null,
            ];
        }

        // Regular relation — read related model class
        try {
            $related = $relation->getRelated()::class;
        } catch (Throwable $e) {
            return [
                'kind' => $detected['kind'],
                'related' => null,
                'morph_types' => null,
                'nullable' => true,
                'pivot' => null,
                'error' => "Could not resolve related model for {$modelClass}::{$methodName}: {$e->getMessage()}",
            ];
        }

        $nullable = $relation instanceof BelongsTo
            ? $this->isForeignKeyNullable($instance, $relation->getForeignKeyName())
            : true;

        $pivot = $relation instanceof BelongsToMany
            ? $this->resolvePivot($relation)
            : null;

        return [
            'kind' => $detected['kind'],
            'related' => $related,
            'morph_types' => null,
            'nullable' => $nullable,
            'pivot' => $pivot,
            'error' => null,
        ];
    }

    protected function isForeignKeyNullable(Model $instance, string $foreignKey): bool
    {
        try {
            $table = $instance->getTable();
            if (! Schema::hasTable($table)) {
                return true;
            }

            foreach (Schema::getColumns($table) as $col) {
                if ($col['name'] === $foreignKey) {
                    return (bool) $col['nullable'];
                }
            }
        } catch (Throwable) {
            // Fall back to nullable when schema inspection is unavailable
        }

        return true;
    }

    /**
     * @return ?array{accessor: string, columns: array<string, string>}
     */
    protected function resolvePivot(BelongsToMany $relation): ?array
    {
        $pivotColumns = $relation->getPivotColumns();
        if ($pivotColumns === []) {
            return null;
        }

        $pivotClass = $relation->getPivotClass();
        $casts = [];
        if (! in_array($pivotClass, [Pivot::class, MorphPivot::class], true) && class_exists($pivotClass)) {
            try {
                $pivotInstance = new $pivotClass;
                $casts = $pivotInstance->getCasts();
            } catch (Throwable) {
            }
        }

        $schemaColumns = [];
        try {
            $pivotTable = $relation->getTable();
            if (Schema::hasTable($pivotTable)) {
                foreach (Schema::getColumns($pivotTable) as $col) {
                    $schemaColumns[$col['name']] = $col;
                }
            }
        } catch (Throwable) {
        }

        $resolvedColumns = [];
        foreach ($pivotColumns as $colName) {
            if (isset($casts[$colName])) {
                $type = $this->mapper->toTypeScript((string) $casts[$colName]);
                if (isset($schemaColumns[$colName]) && $schemaColumns[$colName]['nullable'] && ! str_contains($type, 'null')) {
                    $type .= ' | null';
                }
                $resolvedColumns[$colName] = $type;

                continue;
            }

            if (isset($schemaColumns[$colName])) {
                $base = TypeMapperHelper::dbTypeToTypeScript($schemaColumns[$colName]['type_name']);
                $resolvedColumns[$colName] = $schemaColumns[$colName]['nullable'] ? "{$base} | null" : $base;

                continue;
            }

            $resolvedColumns[$colName] = in_array($colName, ['created_at', 'updated_at'], true)
                ? 'string | null'
                : 'unknown';
        }

        return [
            'accessor' => $relation->getPivotAccessor(),
            'columns' => $resolvedColumns,
        ];
    }
}
