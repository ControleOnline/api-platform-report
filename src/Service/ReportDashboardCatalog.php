<?php

/*
 * Single registry of the app dashboard cards (app-community#2253).
 *
 * The Gestor home dashboard and the Android home-screen widget both read this list through
 * `/report/dashboard/cards`, and both read the values through `/report/dashboard/summary`.
 * A card is registered here once: adding, changing or deactivating it changes the dashboard and the
 * widget options together, without a list duplicated in the app or in the native widget.
 *
 * - `source` says how the value is read. It only points at existing collections, filters and summaries
 *   (orders/people); the business rule stays in the domain module that owns the data.
 * - `permission` is the menu route the user must have; the app hides cards whose route is not in the
 *   user's runtime menu, and the API keeps applying the domain security extensions to every read.
 * - `route` is the screen opened when the card (or the widget metric) is tapped.
 * - `widgetSizes` lists the widget sizes the card fits in; an empty list keeps it out of the widget.
 * - `source.seriesPath`/`seriesValue` (optional) point at the daily buckets of the same summary, for the
 *   widget chart; count cards get a daily count instead, cards without `dateFilter` have no series.
 * - `active: false` removes the card from both catalogs; a widget configured with it shows it as unavailable.
 */

namespace ControleOnline\Service;

class ReportDashboardCatalog
{
    public const PERIODS = ['today', 'week', 'all'];

    private const ORDER = 'ControleOnline\\Entity\\Order';
    private const PEOPLE = 'ControleOnline\\Entity\\People';

    private const CARDS = [
        [
            'id' => 'closed-sales',
            'title' => 'Vendas fechadas',
            'titleKey' => ['store' => 'configs', 'type' => 'metric', 'key' => 'closed_sales'],
            'description' => 'Vendas fechadas pela data do pedido',
            'descriptionKey' => ['store' => 'configs', 'type' => 'metric_hint', 'key' => 'closed_sales_by_order_date'],
            'format' => 'money',
            'icon' => 'credit-card',
            'periods' => self::PERIODS,
            'permission' => 'OrderHistoryPage',
            'route' => 'OrderHistoryPage',
            'widgetSizes' => ['2x1', '4x2'],
            'active' => true,
            'source' => [
                'resource' => self::ORDER,
                'aggregate' => 'summary',
                'summary' => 'sales',
                'groups' => ['order:read'],
                'path' => 'sales.sales.totals.revenue',
                // Daily buckets of the same summary, used for the widget chart.
                'seriesPath' => 'sales.sales.daily',
                'seriesValue' => 'revenue',
                'companyFilter' => 'provider',
                'dateFilter' => 'orderDate',
                'filters' => ['orderType' => 'sale'],
            ],
        ],
        [
            'id' => 'period-orders',
            'title' => 'Pedidos',
            'titleKey' => ['store' => 'configs', 'type' => 'metric', 'key' => 'orders'],
            'description' => 'Todos os tipos, pela data do pedido',
            'descriptionKey' => ['store' => 'configs', 'type' => 'metric_hint', 'key' => 'all_types_by_order_date'],
            'format' => 'integer',
            'icon' => 'file-text',
            'periods' => self::PERIODS,
            'permission' => 'OrderHistoryPage',
            'route' => 'OrderHistoryPage',
            'widgetSizes' => ['2x1', '4x2'],
            'active' => true,
            'source' => [
                'resource' => self::ORDER,
                'aggregate' => 'count',
                'companyFilter' => 'provider',
                'dateFilter' => 'orderDate',
                'filters' => [],
            ],
        ],
        [
            'id' => 'open-orders',
            'title' => 'Em andamento',
            'titleKey' => ['store' => 'configs', 'type' => 'metric', 'key' => 'in_progress'],
            'description' => 'Pedidos de venda abertos',
            'descriptionKey' => ['store' => 'configs', 'type' => 'metric_hint', 'key' => 'open_sale_orders'],
            'format' => 'integer',
            'icon' => 'clock',
            'periods' => [],
            'permission' => 'OrderHistoryPage',
            'route' => 'OrderHistoryPage',
            'widgetSizes' => ['2x1', '4x2'],
            'active' => true,
            'source' => [
                'resource' => self::ORDER,
                'aggregate' => 'count',
                'companyFilter' => 'provider',
                'filters' => ['orderType' => 'sale', 'status.realStatus' => 'open'],
            ],
        ],
        [
            'id' => 'clients',
            'title' => 'Clientes',
            'titleKey' => ['store' => 'configs', 'type' => 'metric', 'key' => 'clients'],
            'description' => 'Clientes vinculados à empresa',
            'descriptionKey' => ['store' => 'configs', 'type' => 'metric_hint', 'key' => 'clients_linked_to_company'],
            'format' => 'integer',
            'icon' => 'users',
            'periods' => [],
            'permission' => 'ClientsIndex',
            'route' => 'ClientsIndex',
            'widgetSizes' => ['2x1', '4x2'],
            'active' => true,
            'source' => [
                'resource' => self::PEOPLE,
                'aggregate' => 'count',
                'companyFilter' => 'link.company',
                'filters' => ['link.linkType' => 'client'],
            ],
        ],
    ];

    /** @var array<int, array<string, mixed>> */
    private array $cards;

    /**
     * @param array<int, array<string, mixed>>|null $cards Only tests replace the registry.
     */
    public function __construct(?array $cards = null)
    {
        $this->cards = $cards ?? self::CARDS;
    }

    /**
     * Active cards in dashboard order, without the server-only `source` block.
     *
     * @return array<int, array<string, mixed>>
     */
    public function publicCards(bool $widgetOnly = false): array
    {
        $cards = [];
        foreach ($this->cards as $position => $card) {
            if (!($card['active'] ?? false)) {
                continue;
            }
            if ($widgetOnly && [] === ($card['widgetSizes'] ?? [])) {
                continue;
            }
            $public = $card;
            unset($public['source']);
            $public['position'] = $position + 1;
            $cards[] = $public;
        }

        return $cards;
    }

    /** Active card by id, with its `source`; null when unknown or deactivated. */
    public function find(string $id): ?array
    {
        foreach ($this->cards as $card) {
            if (($card['id'] ?? null) === $id) {
                return ($card['active'] ?? false) ? $card : null;
            }
        }

        return null;
    }

    /** Changes whenever a public field of any active card changes; clients use it to refresh their copy. */
    public function version(): string
    {
        return substr(hash('sha256', (string) json_encode($this->publicCards())), 0, 12);
    }
}
