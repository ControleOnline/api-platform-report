<?php

namespace ControleOnline\Tests\Service;

use ApiPlatform\Metadata\GetCollection;
use ControleOnline\Service\CollectionSummaryService;
use ControleOnline\Service\ReportDashboardCatalog;
use ControleOnline\Service\ReportDashboardCollectionCounter;
use ControleOnline\Service\ReportDashboardSummaryService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class ReportDashboardSummaryServiceTest extends TestCase
{
    private const NOW = '2026-12-26 15:30:00';

    public function testReadsEveryCardWithTheSameFiltersAsTheDashboard(): void
    {
        $counter = self::counterWithOperations($this->createMock(ReportDashboardCollectionCounter::class));
        $countCalls = [];
        $counter->method('count')->willReturnCallback(function (string $class, array $filters) use (&$countCalls) {
            $countCalls[] = [$class, $filters];
            return 7;
        });
        $summaryCalls = [];
        $summaryService = $this->createMock(CollectionSummaryService::class);
        $summaryService->method('buildSummary')->willReturnCallback(function ($operation, $uri, $context) use (&$summaryCalls) {
            // The real operation (with its declared filters) goes both as argument and in the context.
            self::assertSame($operation, $context['operation']);
            self::assertSame(['stub-filter'], $operation->getFilters());
            self::assertSame(['order:read'], $context['groups']);
            self::assertSame([], $context['request']->query->all());
            $summaryCalls[] = [$operation->getClass(), $operation->getNormalizationContext(), $context['filters']];
            return ['sales' => ['sales' => ['totals' => ['revenue' => 1234.5, 'orders' => 3]]]];
        });

        $service = new ReportDashboardSummaryService(new ReportDashboardCatalog(), $counter, $summaryService);
        $result = $service->summarize(
            42,
            'today',
            ['closed-sales', 'period-orders', 'open-orders', 'clients', 'closed-sales'],
            'America/Sao_Paulo',
            new \DateTimeImmutable(self::NOW, new \DateTimeZone('America/Sao_Paulo'))
        );

        self::assertSame(['closed-sales', 'period-orders', 'open-orders', 'clients'], array_column($result['items'], 'id'));
        self::assertSame([1234.5, 7, 7, 7], array_column($result['items'], 'value'));
        self::assertSame(['ok', 'ok', 'ok', 'ok'], array_column($result['items'], 'status'));
        self::assertSame(['today', 'today', 'current', 'current'], array_column($result['items'], 'period'));
        self::assertSame('2026-12-26T15:30:00-03:00', $result['summary']['updatedAt']);
        self::assertSame(42, $result['summary']['companyId']);

        $day = ['after' => '2026-12-26 00:00:00', 'before' => '2026-12-26 23:59:59'];
        self::assertSame([
            'ControleOnline\\Entity\\Order',
            ['groups' => ['order:read']],
            ['orderType' => 'sale', 'provider' => '/people/42', 'orderDate' => $day, 'summary' => 'sales'],
        ], $summaryCalls[0]);
        self::assertSame(['ControleOnline\\Entity\\Order', ['provider' => '/people/42', 'orderDate' => $day]], $countCalls[0]);
        self::assertSame(['ControleOnline\\Entity\\Order', ['orderType' => 'sale', 'status.realStatus' => 'open', 'provider' => '/people/42']], $countCalls[1]);
        self::assertSame(['ControleOnline\\Entity\\People', ['link.linkType' => 'client', 'link.company' => '/people/42']], $countCalls[2]);
    }

    public function testSummaryCardFailsInsteadOfReadingWithoutTheCollectionFilters(): void
    {
        // No resolvable collection operation: never fall back to a filterless one (api-platform-report#21).
        $summaryService = $this->createMock(CollectionSummaryService::class);
        $summaryService->expects(self::never())->method('buildSummary');
        $service = new ReportDashboardSummaryService(
            new ReportDashboardCatalog(),
            $this->createMock(ReportDashboardCollectionCounter::class),
            $summaryService
        );

        $item = $service->summarize(1, 'today', ['closed-sales'])['items'][0];

        self::assertSame('error', $item['status']);
        self::assertNull($item['value']);
    }

    /** Counter mock that resolves a collection operation carrying a declared filter, like the metadata factory. */
    public static function counterWithOperations(MockObject $counter): MockObject
    {
        $counter->method('collectionOperation')->willReturnCallback(
            static fn (string $class, array $groups = []) => new GetCollection(
                class: $class,
                normalizationContext: ['groups' => $groups],
                filters: ['stub-filter']
            )
        );

        return $counter;
    }

    public function testWeekIsTheLastSevenDaysAndAllHasNoDateLimit(): void
    {
        $service = new ReportDashboardSummaryService(
            new ReportDashboardCatalog(),
            $this->createMock(ReportDashboardCollectionCounter::class),
            $this->createMock(CollectionSummaryService::class)
        );
        $now = new \DateTimeImmutable(self::NOW);

        [$after, $before] = $service->dateWindow('week', $now);
        self::assertSame('2026-12-20 00:00:00', $after->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-26 23:59:59', $before->format('Y-m-d H:i:s'));
        self::assertNull($service->dateWindow('all', $now));
    }

    public function testRemovedCardsAndFailuresAreReportedPerCard(): void
    {
        $counter = $this->createMock(ReportDashboardCollectionCounter::class);
        $counter->method('count')->willThrowException(new \RuntimeException('SQL details'));
        $service = new ReportDashboardSummaryService(new ReportDashboardCatalog(), $counter, $this->createMock(CollectionSummaryService::class));

        $result = $service->summarize(1, 'all', ['gone', 'clients']);

        self::assertSame('unavailable', $result['items'][0]['status']);
        self::assertNull($result['items'][0]['value']);
        self::assertSame('error', $result['items'][1]['status']);
        self::assertNull($result['items'][1]['value']);
        self::assertStringNotContainsString('SQL', (string) $result['items'][1]['error']);
        // Codes the app translates, never a fixed pt-BR text.
        self::assertSame(ReportDashboardSummaryService::ERROR_UNAVAILABLE, $result['items'][0]['error']);
        self::assertSame(ReportDashboardSummaryService::ERROR_LOAD_FAILED, $result['items'][1]['error']);
    }

    public function testSeriesComesFromTheSameSummaryAndPreviousUsesTheSameTimeOfDay(): void
    {
        $summaryCalls = [];
        $summaryService = $this->createMock(CollectionSummaryService::class);
        $summaryService->method('buildSummary')->willReturnCallback(function ($operation, $uri, $context) use (&$summaryCalls) {
            $summaryCalls[] = $context['filters']['orderDate'];
            return ['sales' => ['sales' => [
                'totals' => ['revenue' => count($summaryCalls) * 100],
                'daily' => [
                    ['key' => '2026-12-21', 'revenue' => 50.5],
                    ['key' => '2026-12-26', 'revenue' => 80],
                ],
            ]]];
        });
        $countCalls = [];
        $counter = self::counterWithOperations($this->createMock(ReportDashboardCollectionCounter::class));
        $counter->method('count')->willReturnCallback(function (string $class, array $filters) use (&$countCalls) {
            $countCalls[] = $filters['orderDate'] ?? null;
            return count($countCalls);
        });

        $service = new ReportDashboardSummaryService(new ReportDashboardCatalog(), $counter, $summaryService);
        $result = $service->summarize(
            42,
            'today',
            ['closed-sales', 'period-orders', 'clients'],
            'America/Sao_Paulo',
            new \DateTimeImmutable(self::NOW, new \DateTimeZone('America/Sao_Paulo')),
            ['closed-sales', 'clients'],
            true
        );

        [$sales, $orders, $clients] = $result['items'];
        self::assertSame(100, $sales['value']);
        self::assertSame(200, $sales['previous']);
        self::assertSame(['after' => '2026-12-25 00:00:00', 'before' => '2026-12-25 15:30:00'], $summaryCalls[1]);
        self::assertSame(['after' => '2026-12-20 00:00:00', 'before' => '2026-12-26 23:59:59'], $summaryCalls[2]);
        self::assertSame(
            [['date' => '2026-12-20', 'value' => 0], ['date' => '2026-12-21', 'value' => 50.5], ['date' => '2026-12-22', 'value' => 0],
             ['date' => '2026-12-23', 'value' => 0], ['date' => '2026-12-24', 'value' => 0], ['date' => '2026-12-25', 'value' => 0],
             ['date' => '2026-12-26', 'value' => 80]],
            $sales['series']
        );
        self::assertSame(7, $result['summary']['seriesDays']);

        // Count card: previous window counted, no series unless asked.
        self::assertSame(1, $orders['value']);
        self::assertSame(2, $orders['previous']);
        self::assertNull($orders['series']);
        // Current totals have neither series nor previous.
        self::assertNull($clients['series']);
        self::assertNull($clients['previous']);
    }

    public function testCountCardsGetOneCountPerDayAndWeekComparesTheSevenDaysBefore(): void
    {
        $calls = [];
        $counter = $this->createMock(ReportDashboardCollectionCounter::class);
        $counter->method('count')->willReturnCallback(function (string $class, array $filters) use (&$calls) {
            $calls[] = $filters['orderDate'];
            return 3;
        });
        $service = new ReportDashboardSummaryService(new ReportDashboardCatalog(), $counter, $this->createMock(CollectionSummaryService::class));

        $item = $service->summarize(1, 'week', ['period-orders'], null, new \DateTimeImmutable(self::NOW), ['period-orders'], true)['items'][0];

        self::assertSame(['after' => '2026-12-13 00:00:00', 'before' => '2026-12-19 15:30:00'], $calls[1]);
        self::assertCount(ReportDashboardSummaryService::SERIES_DAYS, $item['series']);
        self::assertSame(['date' => '2026-12-20', 'value' => 3], $item['series'][0]);
        self::assertSame(['after' => '2026-12-26 00:00:00', 'before' => '2026-12-26 23:59:59'], end($calls));
    }

    public function testExtrasAreOptionalAndAllHasNoPreviousWindow(): void
    {
        $counter = $this->createMock(ReportDashboardCollectionCounter::class);
        $counter->method('count')->willReturn(5);
        $service = new ReportDashboardSummaryService(new ReportDashboardCatalog(), $counter, $this->createMock(CollectionSummaryService::class));

        $plain = $service->summarize(1, 'today', ['period-orders'])['items'][0];
        self::assertNull($plain['series']);
        self::assertNull($plain['previous']);

        $all = $service->summarize(1, 'all', ['period-orders'], null, null, [], true)['items'][0];
        self::assertNull($all['previous']);
        self::assertNull($service->previousWindow('all', new \DateTimeImmutable(self::NOW)));
    }

    public function testRejectsMissingCompanyAndUnknownPeriod(): void
    {
        $service = new ReportDashboardSummaryService(
            new ReportDashboardCatalog(),
            $this->createMock(ReportDashboardCollectionCounter::class),
            $this->createMock(CollectionSummaryService::class)
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->summarize(0, 'today', ['clients']);
    }

    public function testLimitsTheNumberOfCardsPerCall(): void
    {
        $service = new ReportDashboardSummaryService(
            new ReportDashboardCatalog(),
            $this->createMock(ReportDashboardCollectionCounter::class),
            $this->createMock(CollectionSummaryService::class)
        );

        $ids = array_map(static fn ($i) => 'x' . $i, range(1, 20));
        self::assertCount(ReportDashboardSummaryService::MAX_CARDS, $service->summarize(1, 'today', $ids)['items']);
    }
}
