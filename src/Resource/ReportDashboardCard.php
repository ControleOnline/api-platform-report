<?php

/*
 * Public view of one dashboard card from ReportDashboardCatalog (app-community#2253).
 * `GET /report/dashboard/cards` feeds the Gestor dashboard; `?widget=1` keeps only the cards the
 * Android widget can show. The server-only `source` block is never serialized.
 */

namespace ControleOnline\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ControleOnline\State\ReportDashboardCardsProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/report/dashboard/cards',
            provider: ReportDashboardCardsProvider::class,
            security: "is_granted('ROLE_HUMAN')",
            paginationEnabled: false,
        ),
    ],
    formats: ['jsonld', 'json'],
    normalizationContext: ['groups' => ['report_dashboard_card:read']]
)]
class ReportDashboardCard
{
    #[ApiProperty(identifier: true)]
    #[Groups(['report_dashboard_card:read'])]
    public string $id = '';

    #[Groups(['report_dashboard_card:read'])]
    public string $title = '';

    #[Groups(['report_dashboard_card:read'])]
    public array $titleKey = [];

    #[Groups(['report_dashboard_card:read'])]
    public string $description = '';

    #[Groups(['report_dashboard_card:read'])]
    public array $descriptionKey = [];

    #[Groups(['report_dashboard_card:read'])]
    public string $format = 'integer';

    #[Groups(['report_dashboard_card:read'])]
    public string $icon = '';

    #[Groups(['report_dashboard_card:read'])]
    public array $periods = [];

    #[Groups(['report_dashboard_card:read'])]
    public string $permission = '';

    #[Groups(['report_dashboard_card:read'])]
    public string $route = '';

    #[Groups(['report_dashboard_card:read'])]
    public array $widgetSizes = [];

    #[Groups(['report_dashboard_card:read'])]
    public int $position = 0;

    public static function fromArray(array $card): self
    {
        $item = new self();
        $item->id = (string) ($card['id'] ?? '');
        $item->title = (string) ($card['title'] ?? '');
        $item->titleKey = is_array($card['titleKey'] ?? null) ? $card['titleKey'] : [];
        $item->description = (string) ($card['description'] ?? '');
        $item->descriptionKey = is_array($card['descriptionKey'] ?? null) ? $card['descriptionKey'] : [];
        $item->format = (string) ($card['format'] ?? 'integer');
        $item->icon = (string) ($card['icon'] ?? '');
        $item->periods = array_values($card['periods'] ?? []);
        $item->permission = (string) ($card['permission'] ?? '');
        $item->route = (string) ($card['route'] ?? '');
        $item->widgetSizes = array_values($card['widgetSizes'] ?? []);
        $item->position = (int) ($card['position'] ?? 0);

        return $item;
    }

    public function getId(): string
    {
        return $this->id;
    }
}
