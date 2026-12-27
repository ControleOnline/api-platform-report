<?php

namespace ControleOnline\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use ControleOnline\Resource\ReportDashboardValue;
use ControleOnline\Service\ReportDashboardSummaryService;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Values of the requested dashboard cards in one call (app-community#2253). */
class ReportDashboardSummaryProvider implements ProviderInterface
{
    public function __construct(private ReportDashboardSummaryService $summaryService)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $filters = is_array($context['filters'] ?? null) ? $context['filters'] : [];
        $cards = $filters['cards'] ?? [];
        $cards = is_array($cards) ? $cards : explode(',', (string) $cards);
        $series = $filters['series'] ?? [];
        $series = is_array($series) ? $series : explode(',', (string) $series);

        try {
            $result = $this->summaryService->summarize(
                (int) ($filters['companyId'] ?? 0),
                (string) ($filters['period'] ?? 'today'),
                $cards,
                isset($filters['timezone']) ? (string) $filters['timezone'] : null,
                null,
                $series,
                in_array((string) ($filters['compare'] ?? ''), ['1', 'true'], true)
            );
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        return new CollectionSummaryResult(
            array_map(static fn (array $item) => ReportDashboardValue::fromArray($item), $result['items']),
            $result['summary']
        );
    }
}
