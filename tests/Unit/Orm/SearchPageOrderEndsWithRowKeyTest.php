<?php

declare(strict_types=1);

namespace Semitexa\Search\Tests\Unit\Orm;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Search\Application\Service\Orm\OrmSearchTranslator;
use Semitexa\Search\Domain\Contract\OrmSearchQueryInterface;
use Semitexa\Search\Domain\Enum\SearchFieldType;
use Semitexa\Search\Domain\Enum\SearchScope;
use Semitexa\Search\Domain\Model\SearchFieldDefinition;
use Semitexa\Search\Domain\Model\SearchIndexDefinition;
use Semitexa\Search\Domain\Model\SearchRequest;
use Semitexa\Search\Domain\Model\SortClause;

/**
 * LIMIT/OFFSET over a non-unique order lets tied rows move between pages:
 * on MySQL 8.4.13, 3000 rows paged by 25 ORDER BY title repeated 959 rows and
 * skipped 959. Every page order now ends with the row key a hit's documentId
 * comes from (`id`, else `uuid`).
 */
final class SearchPageOrderEndsWithRowKeyTest extends TestCase
{
    #[Test]
    public function a_requested_sort_ends_with_the_row_key(): void
    {
        $order = $this->orderFor(RowKeyIdModel::class, [new SortClause('title', 'DESC')]);

        self::assertSame([['title', 'DESC'], ['id', 'ASC']], $order);
    }

    #[Test]
    public function a_default_sort_ends_with_the_row_key(): void
    {
        self::assertSame([['title', 'ASC'], ['id', 'ASC']], $this->orderFor(RowKeyIdModel::class, [], ['title']));
    }

    #[Test]
    public function no_sort_still_orders_by_the_row_key(): void
    {
        self::assertSame([['id', 'ASC']], $this->orderFor(RowKeyIdModel::class));
    }

    #[Test]
    public function a_sort_that_already_names_the_row_key_is_left_as_it_is(): void
    {
        self::assertSame([['id', 'DESC']], $this->orderFor(RowKeyIdModel::class, [new SortClause('id', 'DESC')]));
    }

    #[Test]
    public function an_id_that_is_no_stored_column_does_not_count(): void
    {
        self::assertSame([['uuid', 'ASC']], $this->orderFor(RowKeyUuidModel::class));
    }

    #[Test]
    public function a_model_without_id_uses_its_uuid_column(): void
    {
        self::assertSame([['title', 'ASC'], ['uuid', 'ASC']], $this->orderFor(RowKeyUuidModel::class, [], ['title']));
    }

    #[Test]
    public function without_a_known_row_key_the_order_is_left_as_it_is(): void
    {
        self::assertSame([['title', 'ASC']], $this->orderFor(null, [], ['title']));
    }

    /**
     * @param class-string|null $entityClass
     * @param list<SortClause> $sort
     * @param list<string> $defaultSort
     * @return list<array{string, string}>
     */
    private function orderFor(?string $entityClass, array $sort = [], array $defaultSort = []): array
    {
        $definition = new SearchIndexDefinition(
            name: 'items',
            documentType: 'item',
            fields: [
                new SearchFieldDefinition(name: 'title', type: SearchFieldType::Contains, sortable: true),
                new SearchFieldDefinition(name: 'id', type: SearchFieldType::Keyword, sortable: true),
            ],
            scopeMode: SearchScope::Global,
            entityClass: $entityClass,
            defaultSort: $defaultSort,
        );
        $query = new OrderRecordingSearchQuery();
        (new OrmSearchTranslator())->apply($query, $definition, new SearchRequest(index: 'items', sort: $sort, scope: SearchScope::Global));

        return $query->order;
    }
}

#[FromTable(name: 'row_key_items')]
final class RowKeyIdModel
{
    #[Column(type: MySqlType::Int)]
    public int $id = 0;

    #[Column(type: MySqlType::Varchar, length: 64)]
    public string $title = '';
}

#[FromTable(name: 'row_key_documents')]
final class RowKeyUuidModel
{
    #[Column(type: MySqlType::Varchar, length: 36, name: 'uuid')]
    public string $documentUuid = '';

    #[Column(type: MySqlType::Varchar, length: 64)]
    public string $title = '';

    /** No #[Column], as an #[Aggregate] property has none: no stored column, so not the row key. */
    public int $id = 0;

    public string $note = '';
}

/** Records the ORDER BY terms the translator asks for. */
final class OrderRecordingSearchQuery implements OrmSearchQueryInterface
{
    /** @var list<array{string, string}> */
    public array $order = [];

    public function where(string $column, string $operator, mixed $value): static
    {
        return $this;
    }

    public function orWhere(string $column, string $operator, mixed $value): static
    {
        return $this;
    }

    public function whereIn(string $column, array $values): static
    {
        return $this;
    }

    public function whereBetween(string $column, mixed $from, mixed $to): static
    {
        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): static
    {
        $this->order[] = [$column, $direction];

        return $this;
    }

    public function limit(int $limit): static
    {
        return $this;
    }

    public function offset(int $offset): static
    {
        return $this;
    }

    public function fetchAll(): array
    {
        return [];
    }

    public function count(): int
    {
        return 0;
    }
}
