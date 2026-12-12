<?php

declare(strict_types=1);

namespace Semitexa\Search\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Search\Application\Service\SearchIndexRegistry;
use Semitexa\Search\Application\Service\SearchManager;
use Semitexa\Search\Configuration\SearchConfig;
use Semitexa\Search\Domain\Contract\SearchBackendInterface;
use Semitexa\Search\Domain\Contract\SearchQueryPlannerInterface;
use Semitexa\Search\Domain\Enum\SearchFieldType;
use Semitexa\Search\Domain\Enum\SearchScope;
use Semitexa\Search\Domain\Model\SearchFieldDefinition;
use Semitexa\Search\Domain\Model\SearchIndexDefinition;
use Semitexa\Search\Domain\Model\SearchPlannerPolicy;
use Semitexa\Search\Domain\Model\SearchPlanningResult;
use Semitexa\Search\Domain\Model\SearchRequest;
use Semitexa\Search\Domain\Model\SearchResult;
use Semitexa\Search\Domain\Model\SortClause;
use Semitexa\Search\Exception\SearchIndexNotFoundException;
use Semitexa\Search\Exception\SearchValidationException;

/**
 * A request the index cannot answer is refused, not answered with every row
 * (tk-search-refuses-unsortable-sort-and-textless-query): an unknown filter
 * field was refused, but an unknown or unsortable sort field went to the
 * backend, and text on an index with no searchable field matched nothing
 * and listed everything.
 */
final class SearchManagerRefusesWhatItCannotDoTest extends TestCase
{
    /** @var \ArrayObject<int, SearchRequest> what reached the backend */
    private \ArrayObject $searched;

    protected function setUp(): void
    {
        $this->searched = new \ArrayObject();
    }

    #[Test]
    public function an_unknown_sort_field_is_refused_naming_the_sortable_ones(): void
    {
        try {
            $this->manager()->search(new SearchRequest(index: 'products', sort: [new SortClause('pricee')], scope: SearchScope::Global));
            self::fail('an unknown sort field was searched');
        } catch (SearchValidationException $e) {
            self::assertStringContainsString("Unknown sort field 'pricee' for index 'products'", $e->getMessage());
            self::assertStringContainsString("Sortable fields of index 'products': price", $e->getMessage());
        }
        self::assertCount(0, $this->searched);
    }

    #[Test]
    public function a_field_that_is_not_sortable_is_refused(): void
    {
        $this->expectException(SearchValidationException::class);
        $this->expectExceptionMessage("Field 'title' is not sortable on index 'products'");

        $this->manager()->search(new SearchRequest(index: 'products', sort: [new SortClause('title', 'DESC')], scope: SearchScope::Global));
    }

    #[Test]
    public function a_sortable_field_is_searched(): void
    {
        $this->manager()->search(new SearchRequest(index: 'products', query: 'lamp', sort: [new SortClause('price', 'DESC')], scope: SearchScope::Global));

        self::assertCount(1, $this->searched);
    }

    #[Test]
    public function text_on_an_index_with_no_searchable_field_is_refused(): void
    {
        try {
            $this->manager()->search(new SearchRequest(index: 'orders', query: 'lamp', scope: SearchScope::Global));
            self::fail('text on a filter-only index was searched');
        } catch (SearchValidationException $e) {
            self::assertStringContainsString("Index 'orders' has no searchable field", $e->getMessage());
            self::assertStringContainsString('searchable: true', $e->getMessage());
        }
        self::assertCount(0, $this->searched);
    }

    #[Test]
    public function a_filter_only_search_of_that_index_still_works(): void
    {
        $this->manager()->search(new SearchRequest(index: 'orders', filters: ['status' => 'open'], scope: SearchScope::Global));

        self::assertCount(1, $this->searched);
    }

    #[Test]
    public function a_plan_that_turns_the_text_into_filters_still_works(): void
    {
        $plan = new SearchPlanningResult(query: null, filters: ['status' => 'open'], confidence: 0.9, plannerName: 'fake');

        $this->manager(planner: $plan)->search(new SearchRequest(index: 'orders', query: 'open orders', scope: SearchScope::Global));

        self::assertCount(1, $this->searched);
        self::assertNull($this->searched->getArrayCopy()[0]->query);
    }

    #[Test]
    public function a_planner_fallback_on_that_index_is_refused(): void
    {
        // Below the confidence threshold: the text stays and has no field to match.
        $plan = new SearchPlanningResult(query: null, filters: ['status' => 'open'], confidence: 0.1, plannerName: 'fake');

        $this->expectException(SearchValidationException::class);
        $this->manager(planner: $plan)->search(new SearchRequest(index: 'orders', query: 'open orders', scope: SearchScope::Global));
    }

    #[Test]
    public function an_unknown_index_names_the_registered_ones(): void
    {
        $this->expectException(SearchIndexNotFoundException::class);
        $this->expectExceptionMessage("Search index 'prodcts' is not registered; registered: products, orders");

        $this->manager()->search(new SearchRequest(index: 'prodcts'));
    }

    private function manager(?SearchPlanningResult $planner = null): SearchManager
    {
        $registry = new SearchIndexRegistry();
        $registry->register(new SearchIndexDefinition(
            name: 'products',
            documentType: 'product',
            fields: [
                new SearchFieldDefinition('title', SearchFieldType::Contains, searchable: true),
                new SearchFieldDefinition('price', SearchFieldType::Number, filterable: true, sortable: true),
            ],
            scopeMode: SearchScope::Global,
            plannerEnabled: $planner !== null,
        ));
        $registry->register(new SearchIndexDefinition(
            name: 'orders',
            documentType: 'order',
            fields: [new SearchFieldDefinition('status', SearchFieldType::Enum, filterable: true)],
            scopeMode: SearchScope::Global,
            plannerEnabled: $planner !== null,
        ));

        $backend = new class ($this->searched) implements SearchBackendInterface {
            /** @param \ArrayObject<int, SearchRequest> $searched */
            public function __construct(private readonly \ArrayObject $searched)
            {
            }

            public function supports(SearchIndexDefinition $definition): bool
            {
                return true;
            }

            public function search(SearchIndexDefinition $definition, SearchRequest $request): SearchResult
            {
                $this->searched->append($request);

                return new SearchResult(hits: [], total: 0);
            }
        };
        $plan = $planner ?? new SearchPlanningResult(query: null);
        $fakePlanner = new class ($plan) implements SearchQueryPlannerInterface {
            public function __construct(private readonly SearchPlanningResult $plan)
            {
            }

            public function plan(SearchIndexDefinition $definition, SearchRequest $request, SearchPlannerPolicy $policy): SearchPlanningResult
            {
                return $this->plan;
            }
        };

        $manager = (new \ReflectionClass(SearchManager::class))->newInstanceWithoutConstructor();
        foreach (['registry' => $registry, 'backend' => $backend, 'planner' => $fakePlanner, 'config' => new SearchConfig(plannerEnabled: $planner !== null)] as $name => $value) {
            (new \ReflectionProperty(SearchManager::class, $name))->setValue($manager, $value);
        }

        return $manager;
    }
}
