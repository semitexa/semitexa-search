<?php

declare(strict_types=1);

namespace Semitexa\Search\Tests\Unit\Orm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\QueryRecorder;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Search\Application\Service\Orm\OrmSearchBackend;
use Semitexa\Search\Application\Service\Orm\OrmTableSearchQueryFactory;
use Semitexa\Search\Application\Service\Orm\TableSearchQuery;
use Semitexa\Search\Domain\Enum\SearchFieldType;
use Semitexa\Search\Domain\Enum\SearchMatchStrategy;
use Semitexa\Search\Domain\Enum\SearchScope;
use Semitexa\Search\Domain\Model\SearchFieldDefinition;
use Semitexa\Search\Domain\Model\SearchIndexDefinition;
use Semitexa\Search\Domain\Model\SearchRequest;
use Semitexa\Search\Domain\Model\SortClause;
use Semitexa\Search\Exception\SearchBackendException;

/**
 * A search writes its own SQL, past the ORM's queries: SQLite's LIKE folds the case of A-Z alone, and
 * its order is that of the bytes, so `музей` missed `Музей` and Є, І, Ї, Ґ stood outside the alphabet.
 * The same rows and the same searches on both databases, and one answer.
 */
final class SearchInUkrainianTest extends TestCase
{
    private OrmManager $orm;

    /** @return iterable<string, array{string}> */
    public static function databases(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'MySQL' => ['mysql'];
    }

    protected function tearDown(): void
    {
        if (isset($this->orm)) {
            $this->orm->getAdapter()->execute('DROP TABLE IF EXISTS search_fixture_places');
        }
    }

    #[Test]
    #[DataProvider('databases')]
    public function a_word_is_found_in_any_case(string $driver): void
    {
        $this->places($driver, ['a' => 'Музей історії', 'b' => 'Їжак', 'c' => 'Знижка 50% на вхід', 'd' => 'Знижка 500 грн', 'e' => 'Шлях C:\\музей', 'f' => 'a_b', 'g' => 'aXb']);

        self::assertSame(['a', 'e'], $this->found('музей'));
        self::assertSame(['a'], $this->found('МУЗЕЙ ІСТ'));
        self::assertSame(['b'], $this->found('їжАК'));
        self::assertSame(['c'], $this->found('50%'), 'a percent sign is itself');
        self::assertSame(['f'], $this->found('A_B'), 'and so is an underscore');
        self::assertSame(['e'], $this->found('c:\\МУЗ'), 'and a backslash');
        self::assertSame(['a'], $this->found('музей', SearchMatchStrategy::Prefix));
        self::assertSame(['b'], $this->found('їжак', SearchMatchStrategy::Exact));
    }

    #[Test]
    #[DataProvider('databases')]
    public function hits_are_sorted_by_the_alphabet(string $driver): void
    {
        $this->places($driver, ['a' => 'Яблуко', 'b' => 'їжак', 'c' => 'Ікона', 'd' => 'Єдність', 'e' => 'Ґанок', 'f' => 'Дім', 'g' => 'гора', 'h' => 'Ель', 'i' => 'Ива', 'j' => 'Йод', 'k' => 'Zoo']);

        $alphabet = ['Zoo', 'Ґанок', 'гора', 'Дім', 'Ель', 'Єдність', 'Ива', 'Ікона', 'їжак', 'Йод', 'Яблуко'];
        self::assertSame($alphabet, $this->sorted('title', 'asc'));
        self::assertSame(array_reverse($alphabet), $this->sorted('title', 'desc'));
        self::assertSame($alphabet, $this->sorted(null, null), 'the index\'s own order');
    }

    /** `10` before `9` is the order of words; and rows alike in their name go by the key, which tells every two apart. */
    #[Test]
    #[DataProvider('databases')]
    public function a_number_is_sorted_as_a_number_and_alike_rows_by_the_key(string $driver): void
    {
        $this->places($driver, ['b' => 'Музей', 'c' => 'музей', 'a' => 'МУЗЕЙ', 'd' => 'Архів'], ['b' => 9, 'c' => 10, 'a' => 100, 'd' => 1]);

        self::assertSame(['d', 'b', 'c', 'a'], $this->ids(new SearchRequest(index: 'places', query: null, scope: SearchScope::Global, sort: [new SortClause('visitors', 'asc')])));
        self::assertSame(['d', 'a', 'b', 'c'], $this->ids(new SearchRequest(index: 'places', query: null, scope: SearchScope::Global, sort: [new SortClause('title', 'asc')])));
    }

    /** The key and the numbers go to the database as they are, and stay in their indexes. */
    #[Test]
    public function only_text_is_sorted_by_a_function_on_sqlite(): void
    {
        $this->places('sqlite', ['a' => 'Музей']);
        $this->orm->getAdapter()->execute('CREATE INDEX search_fixture_places_visitors ON search_fixture_places (visitors)');

        $places = $this->index(SearchMatchStrategy::Contains);
        self::assertSame('`visitors` ASC, `id` ASC', $this->orderBy($places, 'visitors'));
        self::assertSame('semitexa_text_order(`title`) ASC, `id` ASC', $this->orderBy($places, 'title'));

        // A key of another name, beside a `uuid` that breaks the ties: both text to the model.
        $this->orm->getAdapter()->execute('CREATE TABLE search_fixture_pages (slug VARCHAR(64) PRIMARY KEY, uuid CHAR(36) NOT NULL, title VARCHAR(191) NOT NULL)');
        $pages = new SearchIndexDefinition(
            name: 'pages',
            documentType: 'page',
            fields: [
                new SearchFieldDefinition(name: 'uuid', type: SearchFieldType::Keyword, sortable: true),
                new SearchFieldDefinition(name: 'slug', type: SearchFieldType::Keyword, sortable: true),
                new SearchFieldDefinition(name: 'title', type: SearchFieldType::Contains, searchable: true, sortable: true),
            ],
            scopeMode: SearchScope::Global,
            entityClass: SearchFixturePage::class,
        );
        self::assertSame('semitexa_text_order(`title`) ASC, `uuid` ASC', $this->orderBy($pages, 'title'));
        self::assertSame('`slug` ASC, `uuid` ASC', $this->orderBy($pages, 'slug'));
    }

    /** The matcher has a limit of its own: the longest query it takes, and the word about one beyond it. */
    #[Test]
    public function a_query_longer_than_the_matcher_takes_is_refused_on_sqlite(): void
    {
        $this->places('sqlite', ['a' => str_repeat('м', 10_001)]);

        self::assertSame(['a'], $this->found(str_repeat('М', 10_000), SearchMatchStrategy::Prefix));
        try {
            $this->found(str_repeat('М', 10_001), SearchMatchStrategy::Prefix);
            self::fail('a query of 10,001 characters was taken');
        } catch (SearchBackendException $e) {
            self::assertStringContainsString('10000 characters at most', (string) $e->getPrevious()?->getMessage());
        }
    }

    /** What the search asks the database to sort by. The recorder is one for the process, so it is given back as it was. */
    private function orderBy(SearchIndexDefinition $index, string $field): string
    {
        $recorder = new \ReflectionClass(QueryRecorder::class);
        $before = $recorder->getStaticProperties();
        $recorder->setStaticPropertyValue('log', []);
        try {
            $this->orm->enableQueryLog();
            $this->backend()->search($index, new SearchRequest(index: $index->name, query: null, scope: SearchScope::Global, sort: [new SortClause($field, 'asc')]));
            $log = $this->orm->drainQueryLog();
        } finally {
            foreach ($before as $name => $value) {
                $recorder->setStaticPropertyValue($name, $value);
            }
        }
        $sql = array_values(array_filter(array_map(static fn (array $entry): string => $entry['sql'], $log), static fn (string $sql): bool => str_contains($sql, 'ORDER BY')))[0];

        return (string) preg_replace('/^.* ORDER BY (.*) LIMIT .*$/s', '$1', $sql);
    }

    /** A query made by hand with an ESCAPE clause of its own keeps the database's own LIKE. */
    #[Test]
    public function an_escape_clause_of_ones_own_is_kept(): void
    {
        $this->places('sqlite', ['a' => '50% off', 'b' => '500 off', 'c' => 'Музей']);
        $ids = static fn (TableSearchQuery $query): array => array_map(static fn (object $row): string => $row->id, $query->orderBy('id')->fetchAll());
        $own = new TableSearchQuery($this->orm->getQueryAdapter(), 'search_fixture_places', " ESCAPE '!'");
        $shipped = new TableSearchQuery($this->orm->getQueryAdapter(), 'search_fixture_places');

        self::assertSame(['a'], $ids($own->whereAnyLike(['title' => '50!%%'])));
        self::assertSame(['a'], $ids($shipped->whereAnyLike(['title' => '50\\%%'])));
        self::assertSame(['c'], $ids($shipped->where('title', 'like', 'музей')));
    }

    /** @return list<string> */
    private function found(string $query, SearchMatchStrategy $strategy = SearchMatchStrategy::Contains): array
    {
        $ids = $this->ids(new SearchRequest(index: 'places', query: $query, scope: SearchScope::Global), $strategy);
        sort($ids);

        return $ids;
    }

    /** @return list<string> the titles in the order they come */
    private function sorted(?string $field, ?string $direction): array
    {
        $request = new SearchRequest(index: 'places', query: null, scope: SearchScope::Global, sort: $field === null ? [] : [new SortClause($field, (string) $direction)]);

        return array_map(static fn ($hit): string => $hit->fields['title'], $this->backend()->search($this->index(SearchMatchStrategy::Contains), $request)->hits);
    }

    /** @return list<string> */
    private function ids(SearchRequest $request, SearchMatchStrategy $strategy = SearchMatchStrategy::Contains): array
    {
        return array_map(static fn ($hit): string => $hit->documentId, $this->backend()->search($this->index($strategy), $request)->hits);
    }

    private function index(SearchMatchStrategy $strategy): SearchIndexDefinition
    {
        return new SearchIndexDefinition(
            name: 'places',
            documentType: 'place',
            fields: [
                new SearchFieldDefinition(name: 'title', type: SearchFieldType::Contains, searchable: true, sortable: true, matchStrategy: $strategy),
                new SearchFieldDefinition(name: 'visitors', type: SearchFieldType::Number, sortable: true),
            ],
            scopeMode: SearchScope::Global,
            entityClass: SearchFixturePlace::class,
            defaultSort: ['title'],
        );
    }

    private function backend(): OrmSearchBackend
    {
        $factory = new OrmTableSearchQueryFactory();
        (new \ReflectionProperty($factory, 'orm'))->setValue($factory, $this->orm);
        $backend = new OrmSearchBackend();
        (new \ReflectionProperty($backend, 'queryFactory'))->setValue($backend, $factory);

        return $backend;
    }

    /**
     * @param array<string, string> $titles by id
     * @param array<string, int> $visitors by id
     */
    private function places(string $driver, array $titles, array $visitors = []): void
    {
        $this->orm = $driver === 'sqlite' ? new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true)) : new OrmManager();
        self::assertSame($driver, $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $db = $this->orm->getAdapter();
        $db->execute('DROP TABLE IF EXISTS search_fixture_places');
        $db->execute('CREATE TABLE search_fixture_places (id VARCHAR(8) PRIMARY KEY, title VARCHAR(191) NOT NULL, visitors INT NOT NULL)' . ($driver === 'mysql' ? ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ''));
        foreach ($titles as $id => $title) {
            $db->execute('INSERT INTO search_fixture_places VALUES (:id, :title, :visitors)', ['id' => $id, 'title' => $title, 'visitors' => $visitors[$id] ?? 0]);
        }
    }
}

#[FromTable(name: 'search_fixture_places')]
final class SearchFixturePlace
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 8)]
        public string $id = '',
        #[Column(type: MySqlType::Varchar, length: 191)]
        public string $title = '',
        #[Column(type: MySqlType::Int)]
        public int $visitors = 0,
    ) {}
}

#[FromTable(name: 'search_fixture_pages')]
final class SearchFixturePage
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $slug = '',
        #[Column(type: MySqlType::Char, length: 36)]
        public string $uuid = '',
        #[Column(type: MySqlType::Varchar, length: 191)]
        public string $title = '',
    ) {}
}
