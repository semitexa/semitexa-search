<?php

declare(strict_types=1);

namespace Semitexa\Search\Application\Service\Orm;

use Semitexa\Orm\Attribute\Aggregate;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Search\Domain\Contract\OrmSearchQueryInterface;
use Semitexa\Search\Exception\SearchBackendException;
use Semitexa\Search\Domain\Contract\GroupedLikeSearchQueryInterface;
use Semitexa\Search\Domain\Enum\SearchMatchStrategy;
use Semitexa\Search\Domain\Enum\SearchScope;
use Semitexa\Search\Domain\Model\SearchFieldDefinition;
use Semitexa\Search\Domain\Model\SearchIndexDefinition;
use Semitexa\Search\Domain\Model\SearchRequest;

final class OrmSearchTranslator
{
    /**
     * Apply tenant scope, filters, text query predicates, sorting, and pagination
     * to an ORM query based on the search request and index definition.
     */
    public function apply(
        OrmSearchQueryInterface $query,
        SearchIndexDefinition $definition,
        SearchRequest $request,
    ): OrmSearchQueryInterface {
        $query = $this->applyTenantScope($query, $definition, $request);
        $query = $this->applyFilters($query, $definition, $request);
        $query = $this->applyTextQuery($query, $definition, $request);
        $query = $this->applySorting($query, $definition, $request);
        $query = $this->applyPagination($query, $request);

        return $query;
    }

    private function applyTenantScope(OrmSearchQueryInterface $query, SearchIndexDefinition $definition, SearchRequest $request): OrmSearchQueryInterface
    {
        // The index decides, not only the request: a request that reached a
        // backend without SearchManager (scope Global, or no tenant id) would
        // otherwise have searched every tenant.
        if ($definition->requiresTenantScope() && ($request->scope !== SearchScope::Tenant || $request->tenantId === null)) {
            throw new \LogicException("Index '{$definition->name}' is per tenant and the request names no tenant.");
        }
        if ($request->scope === SearchScope::Tenant && $request->tenantId !== null) {
            $query = $query->where('tenant_id', '=', $request->tenantId);
        }

        return $query;
    }

    private function applyFilters(
        OrmSearchQueryInterface $query,
        SearchIndexDefinition $definition,
        SearchRequest $request,
    ): OrmSearchQueryInterface {
        foreach ($request->filters as $fieldName => $value) {
            $field = $definition->getField($fieldName);

            if ($field === null || !$field->filterable) {
                continue;
            }

            $column = $field->resolvedColumn();
            $query = $this->applyFilterValue($query, $column, $field, $value);
        }

        return $query;
    }

    private function applyFilterValue(
        OrmSearchQueryInterface $query,
        string $column,
        SearchFieldDefinition $field,
        mixed $value,
    ): OrmSearchQueryInterface {
        if (is_array($value) && (array_key_exists('from', $value) || array_key_exists('to', $value))) {
            return $this->applyRangeFilter($query, $column, $value);
        }

        if (is_array($value)) {
            return $query->whereIn($column, $value);
        }

        return $query->where($column, '=', $value);
    }

    /**
     * @param array{from?: scalar, to?: scalar} $range
     */
    private function applyRangeFilter(OrmSearchQueryInterface $query, string $column, array $range): OrmSearchQueryInterface
    {
        if (isset($range['from']) && isset($range['to'])) {
            return $query->whereBetween($column, $range['from'], $range['to']);
        }

        if (isset($range['from'])) {
            return $query->where($column, '>=', $range['from']);
        }

        if (isset($range['to'])) {
            return $query->where($column, '<=', $range['to']);
        }

        return $query;
    }

    private function applyTextQuery(
        OrmSearchQueryInterface $query,
        SearchIndexDefinition $definition,
        SearchRequest $request,
    ): OrmSearchQueryInterface {
        if ($request->query === null) {
            return $query;
        }

        $searchableFields = $definition->searchableFields();

        if (empty($searchableFields)) {
            return $query;
        }

        $patternByColumn = [];
        foreach ($searchableFields as $field) {
            $patternByColumn[$field->resolvedColumn()] = $this->buildLikePattern($field->matchStrategy, $request->query);
        }

        // One group AND-ed with the tenant and filters: as one orWhere per
        // field, `lamp status:active` read (tenant AND status) OR title LIKE,
        // and inactive lamps came back.
        if ($query instanceof GroupedLikeSearchQueryInterface) {
            return $query->whereAnyLike($patternByColumn);
        }
        // A project's own query class from before the grouped match: one
        // column is a plain condition; several would need the OR that leaked.
        if (count($patternByColumn) === 1) {
            return $query->where((string) array_key_first($patternByColumn), 'LIKE', reset($patternByColumn));
        }

        throw new SearchBackendException(sprintf(
            "Index '%s' searches %d columns, and %s cannot match them as one group: implement %s.",
            $definition->name,
            count($patternByColumn),
            $query::class,
            GroupedLikeSearchQueryInterface::class,
        ));
    }

    private function buildLikePattern(SearchMatchStrategy $strategy, string $query): string
    {
        // The backslash first: it is the LIKE escape character, so a literal
        // one in the query must be doubled before \% and \_ are introduced,
        // or `50\%` turns the user's own % back into a wildcard.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);

        return match ($strategy) {
            SearchMatchStrategy::Exact => $escaped,
            SearchMatchStrategy::Prefix => $escaped . '%',
            SearchMatchStrategy::Contains => '%' . $escaped . '%',
        };
    }

    /**
     * The requested sort, else the index's default, then the row key: LIMIT
     * and OFFSET over a non-unique order let the database put tied rows in a
     * different order on each page. Measured on MySQL 8.4.13, 3000 rows paged
     * by 25 ORDER BY title (7 distinct values): 959 rows came twice and 959
     * never; with `, id` every row came once.
     */
    private function applySorting(
        OrmSearchQueryInterface $query,
        SearchIndexDefinition $definition,
        SearchRequest $request,
    ): OrmSearchQueryInterface {
        $ordered = [];
        if (!empty($request->sort)) {
            foreach ($request->sort as $clause) {
                $field = $definition->getField($clause->field);
                if ($field !== null && $field->sortable) {
                    $query = $query->orderBy($field->resolvedColumn(), $clause->normalizedDirection());
                    $ordered[] = $field->resolvedColumn();
                }
            }
        } else {
            foreach ($definition->defaultSort as $column) {
                $query = $query->orderBy($column, 'ASC');
                $ordered[] = $column;
            }
        }

        $rowKey = self::rowKey($definition);
        if ($rowKey !== null && !in_array($rowKey, $ordered, true)) {
            $query = $query->orderBy($rowKey, 'ASC');
        }

        return $query;
    }

    /**
     * The column a hit's documentId comes from (OrmSearchBackend: `id`, else
     * `uuid`), when the index's entity model has one. Unknown without an
     * entityClass: a project's own query factory may have neither column.
     */
    private static function rowKey(SearchIndexDefinition $definition): ?string
    {
        $class = $definition->entityClass;
        if ($class === null || !class_exists($class)) {
            return null;
        }
        $columns = [];
        foreach ((new \ReflectionClass($class))->getProperties() as $property) {
            // Only a stored column: the ORM stores none for an #[Aggregate] or a
            // property without #[Column]. Read, not instantiated: a search never
            // fails on a model's attribute.
            $column = $property->getAttributes(Column::class)[0] ?? null;
            if ($column === null || $property->getAttributes(Aggregate::class) !== []) {
                continue;
            }
            $arguments = $column->getArguments();
            $name = $arguments['name'] ?? $arguments[6] ?? null;
            $columns[] = is_string($name) && $name !== '' ? $name : $property->getName();
        }

        return in_array('id', $columns, true) ? 'id' : (in_array('uuid', $columns, true) ? 'uuid' : null);
    }

    private function applyPagination(OrmSearchQueryInterface $query, SearchRequest $request): OrmSearchQueryInterface
    {
        return $query->limit($request->limit)->offset($request->offset);
    }
}
