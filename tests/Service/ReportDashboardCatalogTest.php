<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\ReportDashboardCatalog;
use PHPUnit\Framework\TestCase;

class ReportDashboardCatalogTest extends TestCase
{
    public function testEveryRegisteredCardHasTheContractTheDashboardAndTheWidgetRead(): void
    {
        $cards = (new ReportDashboardCatalog())->publicCards();
        self::assertNotEmpty($cards);

        $ids = [];
        foreach ($cards as $card) {
            $ids[] = $card['id'];
            self::assertMatchesRegularExpression('/^[a-z0-9-]+$/', $card['id']);
            self::assertNotSame('', $card['title']);
            self::assertContains($card['format'], ['money', 'integer', 'percent', 'text']);
            self::assertNotSame('', $card['permission']);
            self::assertNotSame('', $card['route']);
            self::assertArrayNotHasKey('source', $card, 'The query source must stay on the server.');
            self::assertSame([], array_diff($card['periods'], ReportDashboardCatalog::PERIODS));
            self::assertSame([], array_diff($card['widgetSizes'], ['2x1', '4x2']));
        }
        self::assertSame($ids, array_values(array_unique($ids)), 'Card ids are stable and unique.');
        self::assertSame(['closed-sales', 'period-orders', 'open-orders', 'clients'], $ids);
    }

    public function testANewCardAppearsInTheWidgetCatalogAndADeactivatedOneDisappears(): void
    {
        $catalog = new ReportDashboardCatalog([
            ['id' => 'a', 'title' => 'A', 'active' => true, 'widgetSizes' => ['2x1'], 'source' => ['x' => 1]],
            ['id' => 'b', 'title' => 'B', 'active' => false, 'widgetSizes' => ['2x1']],
            ['id' => 'c', 'title' => 'C', 'active' => true, 'widgetSizes' => []],
            ['id' => 'd', 'title' => 'D', 'active' => true, 'widgetSizes' => ['4x2']],
        ]);

        self::assertSame(['a', 'c', 'd'], array_column($catalog->publicCards(), 'id'));
        self::assertSame(['a', 'd'], array_column($catalog->publicCards(true), 'id'));
        self::assertNull($catalog->find('b'));
        self::assertNull($catalog->find('missing'));
        self::assertSame(['x' => 1], $catalog->find('a')['source']);
    }

    public function testVersionChangesWhenACardChanges(): void
    {
        $before = new ReportDashboardCatalog([['id' => 'a', 'title' => 'A', 'active' => true, 'widgetSizes' => ['2x1']]]);
        $after = new ReportDashboardCatalog([['id' => 'a', 'title' => 'A2', 'active' => true, 'widgetSizes' => ['2x1']]]);

        self::assertNotSame($before->version(), $after->version());
        self::assertSame($before->version(), (new ReportDashboardCatalog([['id' => 'a', 'title' => 'A', 'active' => true, 'widgetSizes' => ['2x1']]]))->version());
    }
}
