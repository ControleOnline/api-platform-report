<?php

/*
 * Values of the dashboard cards in one call (app-community#2253).
 *
 * Used by the Gestor dashboard and by the Android widget, so both show the same number for the same
 * company and period. Each card value comes from the existing collections and summaries named in
 * ReportDashboardCatalog; nothing here recalculates a business rule. A failing card returns its own
 * error and does not fail the others.
 */

namespace ControleOnline\Service;

use Symfony\Component\HttpFoundation\Request;

class ReportDashboardSummaryService
{
    public const MAX_CARDS = 8;

    public function __construct(
        private ReportDashboardCatalog $catalog,
        private ReportDashboardCollectionCounter $counter,
        private CollectionSummaryService $collectionSummaryService
    ) {
    }

    /**
     * @param string[] $cardIds
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function summarize(int $companyId, string $period, array $cardIds, ?string $timezone = null, ?\DateTimeImmutable $now = null): array
    {
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('companyId is required.');
        }
        if (!in_array($period, ReportDashboardCatalog::PERIODS, true)) {
            throw new \InvalidArgumentException('period must be one of: ' . implode(', ', ReportDashboardCatalog::PERIODS) . '.');
        }

        $zone = $this->resolveTimezone($timezone);
        $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone($zone);
        $updatedAt = $now->format(\DateTimeInterface::ATOM);
        $cardIds = array_slice(array_values(array_unique(array_filter(
            array_map(static fn ($id) => trim((string) $id), $cardIds),
            static fn (string $id) => '' !== $id
        ))), 0, self::MAX_CARDS);

        $items = [];
        foreach ($cardIds as $cardId) {
            $items[] = $this->summarizeCard($cardId, $companyId, $period, $now, $updatedAt);
        }

        return [
            'items' => $items,
            'summary' => [
                'companyId' => $companyId,
                'period' => $period,
                'timezone' => $zone->getName(),
                'updatedAt' => $updatedAt,
                'catalogVersion' => $this->catalog->version(),
            ],
        ];
    }

    /** Date window of a period, as the dashboard builds it: today, the last 7 days including today, or no limit. */
    public function dateWindow(string $period, \DateTimeImmutable $now): ?array
    {
        return match ($period) {
            'today' => [$now->setTime(0, 0, 0), $now->setTime(23, 59, 59)],
            'week' => [$now->modify('-6 days')->setTime(0, 0, 0), $now->setTime(23, 59, 59)],
            default => null,
        };
    }

    private function summarizeCard(string $cardId, int $companyId, string $period, \DateTimeImmutable $now, string $updatedAt): array
    {
        $card = $this->catalog->find($cardId);
        $item = [
            'id' => $cardId,
            'status' => 'ok',
            'value' => null,
            'previous' => null,
            'format' => $card['format'] ?? null,
            'period' => null,
            'updatedAt' => $updatedAt,
            'error' => null,
        ];

        if (null === $card) {
            // Removed or deactivated: the widget shows it as unavailable instead of an old value.
            return ['status' => 'unavailable', 'error' => 'Card indisponível.'] + $item;
        }

        $periodical = [] !== ($card['periods'] ?? []);
        $item['period'] = $periodical ? $period : 'current';

        try {
            $item['value'] = $this->readValue($card['source'], $companyId, $periodical ? $period : 'all', $now);
        } catch (\Throwable) {
            // Never leak query details to the widget; the card just reports that it could not be read.
            $item['status'] = 'error';
            $item['error'] = 'Não foi possível carregar.';
        }

        return $item;
    }

    private function readValue(array $source, int $companyId, string $period, \DateTimeImmutable $now): int|float|null
    {
        $filters = $source['filters'] ?? [];
        $filters[$source['companyFilter']] = sprintf('/people/%d', $companyId);

        $window = isset($source['dateFilter']) ? $this->dateWindow($period, $now) : null;
        if (null !== $window) {
            $filters[$source['dateFilter']] = [
                'after' => $window[0]->format('Y-m-d H:i:s'),
                'before' => $window[1]->format('Y-m-d H:i:s'),
            ];
        }

        if ('count' === $source['aggregate']) {
            return $this->counter->count($source['resource'], $filters);
        }

        $filters['summary'] = $source['summary'];
        $summary = $this->buildSummary($source, $filters);

        $value = $summary;
        foreach (explode('.', $source['path']) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                throw new \UnexpectedValueException('Summary without ' . $source['path']);
            }
            $value = $value[$segment];
        }
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Summary value is not numeric.');
        }

        return 0 + $value;
    }

    /**
     * Summary of the real collection operation (api-platform-report#21).
     *
     * A bare `new GetCollection()` declares no filters, so ApiPlatform's FilterExtension returned early and
     * companyFilter, dateFilter and filters were silently dropped. The operation now comes from the same
     * metadata factory as the count cards. The empty request keeps the dashboard's own query string
     * (companyId, period, cards, ...) out of the collection filters, exactly like the counter.
     */
    private function buildSummary(array $source, array $filters): array
    {
        $groups = $source['groups'] ?? [];
        $operation = $this->counter->collectionOperation($source['resource'], $groups);
        if (null === $operation) {
            throw new \RuntimeException(sprintf('No collection for %s.', $source['resource']));
        }

        $context = [
            'filters' => $filters,
            'operation' => $operation,
            'resource_class' => $source['resource'],
            'request' => new Request(),
        ];
        if ([] !== $groups) {
            $context['groups'] = $groups;
        }

        return $this->collectionSummaryService->buildSummary($operation, [], $context) ?? [];
    }

    private function resolveTimezone(?string $timezone): \DateTimeZone
    {
        if ($timezone && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            return new \DateTimeZone($timezone);
        }

        return new \DateTimeZone(date_default_timezone_get());
    }
}
