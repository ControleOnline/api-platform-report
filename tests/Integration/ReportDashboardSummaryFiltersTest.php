<?php

namespace ControleOnline\Tests\Integration;

use ApiPlatform\Doctrine\Orm\Extension\FilterExtension;
use ControleOnline\Service\CollectionSummaryResolverInterface;
use ControleOnline\Service\CollectionSummaryService;
use ControleOnline\Service\ReportDashboardCatalog;
use ControleOnline\Service\ReportDashboardCollectionCounter;
use ControleOnline\Service\ReportDashboardSummaryService;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\QueryBuilder;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/*
 * Summary cards apply the same company, period and fixed filters as the count cards (api-platform-report#21).
 *
 * Runs inside the API composition (module-checks): the Order metadata, its declared ApiFilters, the real
 * FilterExtension and the real CollectionSummaryService come from the booted container; buildSummary is
 * not mocked. Only the sales resolver, the last step that would run SQL, is replaced: it evaluates the
 * conditions of the filtered query it receives against in-memory orders, so the value changes only if the
 * filters really reached the query. There is no database in CI.
 */
class ReportDashboardSummaryFiltersTest extends KernelTestCase
{
    private const ORDER = 'ControleOnline\\Entity\\Order';
    private const PEOPLE = 'ControleOnline\\Entity\\People';
    private const PEOPLE_PROVIDER = 'ControleOnline\\State\\PeopleItemProvider';
    private const SALES_RESOLVER = 'ControleOnline\\Service\\OrderSalesSummaryResolver';
    private const TODAY = '2026-12-26 15:30:00';

    /** provider, orderDate, orderType, revenue */
    private const ORDERS = [
        [42, '2026-12-26 09:00:00', 'sale', 100.0],
        [42, '2026-12-26 20:00:00', 'sale', 50.0],
        [42, '2026-12-10 10:00:00', 'sale', 1000.0],
        [42, '2026-12-26 11:00:00', 'purchase', 7.0],
        [43, '2026-12-26 10:00:00', 'sale', 300.0],
        [43, '2026-11-01 10:00:00', 'sale', 3000.0],
    ];

    /** @var QueryBuilder[] */
    private array $queries = [];
    private ReportDashboardCollectionCounter $counter;
    private CollectionSummaryService $summaryService;

    // module-checks runs phpunit from the api-community root without KERNEL_CLASS in the environment.
    protected static function getKernelClass(): string
    {
        return $_ENV['KERNEL_CLASS'] ?? $_SERVER['KERNEL_CLASS'] ?? 'App\\Kernel';
    }

    public function testCompanyAndPeriodRestrictTheClosedSalesSummary(): void
    {
        $service = $this->dashboard();
        $now = new \DateTimeImmutable(self::TODAY, new \DateTimeZone('America/Sao_Paulo'));

        $today = $this->closedSales($service, 42, 'today', $now);
        $all = $this->closedSales($service, 42, 'all', $now);
        $otherCompany = $this->closedSales($service, 43, 'today', $now);

        self::assertSame(150.0, $today, 'today: only company 42 sales of 2026-12-26');
        self::assertSame(1150.0, $all, 'all: every company 42 sale, no date limit');
        self::assertNotSame($today, $all);
        self::assertSame(300.0, $otherCompany, 'company 43 never sums company 42 sales');

        [$todayQuery, $allQuery] = $this->queries;
        self::assertStringContainsString('o.provider', $todayQuery->getDQL());
        self::assertStringContainsString('o.orderDate', $todayQuery->getDQL());
        self::assertStringContainsString('o.orderType', $todayQuery->getDQL());
        self::assertStringNotContainsString('o.orderDate', $allQuery->getDQL());
    }

    public function testSummaryUsesTheOrderListOperationWithItsFilters(): void
    {
        $counter = static::getContainer()->get(ReportDashboardCollectionCounter::class);
        $operation = $counter->collectionOperation(self::ORDER, ['order:read']);

        self::assertInstanceOf(Operation::class, $operation);
        self::assertContains('order:read', (array) ($operation->getNormalizationContext()['groups'] ?? []));
        self::assertNotEmpty($operation->getFilters(), 'the declared ApiFilters must travel with the operation');
    }

    private function closedSales(ReportDashboardSummaryService $service, int $companyId, string $period, \DateTimeImmutable $now): mixed
    {
        $item = $service->summarize($companyId, $period, ['closed-sales'], 'America/Sao_Paulo', $now)['items'][0];
        if ('ok' !== $item['status']) {
            // The service hides the cause from the widget; replay the same summary call to surface it here.
            $operation = $this->counter->collectionOperation(self::ORDER, ['order:read']);
            $this->summaryService->buildSummary($operation, [], [
                'filters' => ['orderType' => 'sale', 'provider' => '/people/' . $companyId, 'summary' => 'sales'],
                'operation' => $operation,
                'resource_class' => self::ORDER,
                'groups' => ['order:read'],
                'request' => new Request(),
            ]);
        }
        self::assertSame('ok', $item['status'], sprintf('closed-sales %d/%s: %s', $companyId, $period, (string) $item['error']));

        return $item['value'];
    }

    private function dashboard(): ReportDashboardSummaryService
    {
        self::bootKernel();
        $container = static::getContainer();
        // `/people/{id}` in the company filter is resolved by PeopleItemProvider, which needs a logged user and
        // the database (its company-scope guard). Only that lookup is swapped for a Doctrine reference; the
        // IriConverter, SearchFilter and DateFilter stay real. Must run before any filter is instantiated.
        $peopleManager = $container->get('doctrine')->getManagerForClass(self::PEOPLE);
        $container->set(self::PEOPLE_PROVIDER, new class ($peopleManager) implements ProviderInterface {
            public function __construct(private object $manager)
            {
            }

            public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
            {
                return $this->manager->getReference(ReportDashboardSummaryFiltersTest::peopleClass(), (int) ($uriVariables['id'] ?? 0));
            }
        });

        /** @var ReportDashboardCollectionCounter $counter */
        $counter = static::getContainer()->get(ReportDashboardCollectionCounter::class);

        // Same metadata factory, registry and extensions the container gave the counter; only the filter
        // extension is kept, the security ones need a logged user and a database.
        $read = static fn (string $property) => (new \ReflectionProperty(ReportDashboardCollectionCounter::class, $property))->getValue($counter);
        $extensions = [];
        foreach ($read('collectionExtensions') as $extension) {
            if ($extension instanceof FilterExtension) {
                $extensions[] = $extension;
            }
        }
        self::assertNotEmpty($extensions, 'FilterExtension must be registered');

        $this->counter = $counter;
        $this->summaryService = $summaryService = new CollectionSummaryService(
            $read('resourceMetadataCollectionFactory'),
            $read('managerRegistry'),
            $extensions,
            // Same Doctrine links handlers the container gives the real summary service.
            (new \ReflectionProperty(CollectionSummaryService::class, 'handleLinksLocator'))->getValue(
                static::getContainer()->get(CollectionSummaryService::class)
            ),
            $this->resolverLocator()
        );

        return new ReportDashboardSummaryService(new ReportDashboardCatalog(), $counter, $summaryService);
    }

    private function resolverLocator(): ContainerInterface
    {
        $resolver = new class (fn (QueryBuilder $query) => $this->revenue($query)) implements CollectionSummaryResolverInterface {
            public function __construct(private \Closure $revenue)
            {
            }

            public function resolve(Operation $operation, string $resourceClass, array $summaryField, QueryBuilder $filteredIdsQueryBuilder, array $uriVariables = [], array $context = []): mixed
            {
                return ['sales' => ['totals' => ['revenue' => ($this->revenue)($filteredIdsQueryBuilder)]]];
            }
        };

        return new class ($resolver) implements ContainerInterface {
            public function __construct(private object $resolver)
            {
            }

            public function get(string $id): mixed
            {
                return $this->resolver;
            }

            public function has(string $id): bool
            {
                return ReportDashboardSummaryFiltersTest::salesResolverId() === $id;
            }
        };
    }

    public static function peopleClass(): string
    {
        return self::PEOPLE;
    }

    public static function salesResolverId(): string
    {
        return self::SALES_RESOLVER;
    }

    /** Sums the in-memory orders that satisfy the `o.<field> (=|>=|<=) :param` conditions of the query. */
    private function revenue(QueryBuilder $query): float
    {
        $this->queries[] = clone $query;
        preg_match_all('/\bo\.(provider|orderDate|orderType)\)?\s*(>=|<=|=)\s*(?:LOWER\()?:(\w+)/', $query->getDQL(), $matches, PREG_SET_ORDER);

        $conditions = [];
        foreach ($matches as [, $field, $operator, $name]) {
            $value = $query->getParameter($name)?->getValue();
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif (is_object($value) && method_exists($value, 'getId')) {
                $value = $value->getId();
            }
            $conditions[] = [$field, $operator, (string) $value];
        }

        $total = 0.0;
        foreach (self::ORDERS as [$provider, $orderDate, $orderType, $revenue]) {
            $row = ['provider' => (string) $provider, 'orderDate' => $orderDate, 'orderType' => $orderType];
            foreach ($conditions as [$field, $operator, $value]) {
                $matchesCondition = match ($operator) {
                    '=' => $row[$field] === $value,
                    '>=' => strcmp($row[$field], $value) >= 0,
                    '<=' => strcmp($row[$field], $value) <= 0,
                };
                if (!$matchesCondition) {
                    continue 2;
                }
            }
            $total += $revenue;
        }

        return $total;
    }
}
