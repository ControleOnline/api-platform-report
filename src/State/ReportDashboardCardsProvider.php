<?php

namespace ControleOnline\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use ControleOnline\Resource\ReportDashboardCard;
use ControleOnline\Service\ReportDashboardCatalog;

/** Lists the dashboard catalog (app-community#2253); `widget=1` keeps only widget-compatible cards. */
class ReportDashboardCardsProvider implements ProviderInterface
{
    public function __construct(private ReportDashboardCatalog $catalog)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $filters = is_array($context['filters'] ?? null) ? $context['filters'] : [];
        $widgetOnly = in_array((string) ($filters['widget'] ?? ''), ['1', 'true'], true);

        return new CollectionSummaryResult(
            array_map(
                static fn (array $card) => ReportDashboardCard::fromArray($card),
                $this->catalog->publicCards($widgetOnly)
            ),
            ['catalogVersion' => $this->catalog->version()]
        );
    }
}
