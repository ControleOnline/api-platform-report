<?php

/*
 * Values of the dashboard cards in one call (app-community#2253).
 *
 * Used by the Gestor dashboard and by the Android widget, so both show the same number for the same
 * company and period. Each card value comes from the existing collections and summaries named in
 * ReportDashboardCatalog; nothing here recalculates a business rule. A failing card returns its own
 * error and does not fail the others.
 *
 * Optional extras for the widget chart (Luiz, 2026-12-26):
 * - `series`: cards that also get the daily values of the last SERIES_DAYS days (ending today). A card
 *   whose source has `seriesPath` reads them from the same summary as its value; a count card counts
 *   each day; a card without a date filter has no series (null) and the widget degrades to the value.
 * - `compare`: periodical cards also get `previous`, the value of the previous window of the same length
 *   up to the same time of day (today → yesterday until now; week → the 7 days before), so the variation
 *   compares like with like. `all` has no previous window.
 * Errors are codes (`card_unavailable`, `load_failed`) that the app translates.
 */

namespace ControleOnline\Service;

use Symfony\Component\HttpFoundation\Request;

class ReportDashboardSummaryService
{
    public const MAX_CARDS = 8;
    public const MAX_SERIES_CARDS = 2;
    public const SERIES_DAYS = 7;
    public const ERROR_UNAVAILABLE = 'card_unavailable';
    public const ERROR_LOAD_FAILED = 'load_failed';

    public function __construct(
        private ReportDashboardCatalog $catalog,
        private ReportDashboardCollectionCounter $counter,
        private CollectionSummaryService $collectionSummaryService
    ) {
    }

    /**
     * @param string[] $cardIds
     * @param string[] $seriesCardIds cards (among $cardIds) that also return the daily series
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function summarize(
        int $companyId,
        string $period,
        array $cardIds,
        ?string $timezone = null,
        ?\DateTimeImmutable $now = null,
        array $seriesCardIds = [],
        bool $compare = false
    ): array {
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('companyId is required.');
        }
        if (!in_array($period, ReportDashboardCatalog::PERIODS, true)) {
            throw new \InvalidArgumentException('period must be one of: ' . implode(', ', ReportDashboardCatalog::PERIODS) . '.');
        }

        $zone = $this->resolveTimezone($timezone);
        $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone($zone);
        $updatedAt = $now->format(\DateTimeInterface::ATOM);
        $cardIds = array_slice($this->cleanIds($cardIds), 0, self::MAX_CARDS);
        $seriesCardIds = array_slice(array_values(array_intersect($this->cleanIds($seriesCardIds), $cardIds)), 0, self::MAX_SERIES_CARDS);

        $items = [];
        foreach ($cardIds as $cardId) {
            $items[] = $this->summarizeCard($cardId, $companyId, $period, $now, $updatedAt, in_array($cardId, $seriesCardIds, true), $compare);
        }

        return [
            'items' => $items,
            'summary' => [
                'companyId' => $companyId,
                'period' => $period,
                'timezone' => $zone->getName(),
                'updatedAt' => $updatedAt,
                'catalogVersion' => $this->catalog->version(),
                'seriesDays' => self::SERIES_DAYS,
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

    /** Window right before the period, with the same length and cut at the same time of day as now. */
    public function previousWindow(string $period, \DateTimeImmutable $now): ?array
    {
        return match ($period) {
            'today' => [$now->modify('-1 day')->setTime(0, 0, 0), $now->modify('-1 day')],
            'week' => [$now->modify('-13 days')->setTime(0, 0, 0), $now->modify('-7 days')],
            default => null,
        };
    }

    private function summarizeCard(
        string $cardId,
        int $companyId,
        string $period,
        \DateTimeImmutable $now,
        string $updatedAt,
        bool $withSeries,
        bool $compare
    ): array {
        $card = $this->catalog->find($cardId);
        $item = [
            'id' => $cardId,
            'status' => 'ok',
            'value' => null,
            'previous' => null,
            'series' => null,
            'format' => $card['format'] ?? null,
            'period' => null,
            'updatedAt' => $updatedAt,
            'error' => null,
        ];

        if (null === $card) {
            // Removed or deactivated: the widget shows it as unavailable instead of an old value.
            return ['status' => 'unavailable', 'error' => self::ERROR_UNAVAILABLE] + $item;
        }

        $source = $card['source'];
        $periodical = [] !== ($card['periods'] ?? []);
        $item['period'] = $periodical ? $period : 'current';
        $dated = $periodical && isset($source['dateFilter']);

        try {
            $item['value'] = $this->readValue($source, $companyId, $dated ? $this->dateWindow($period, $now) : null);
        } catch (\Throwable) {
            // Never leak query details to the widget; the card just reports that it could not be read.
            return ['status' => 'error', 'error' => self::ERROR_LOAD_FAILED] + $item;
        }

        // The extras never fail the card: without them the widget shows the value alone.
        if ($compare && $dated && null !== ($window = $this->previousWindow($period, $now))) {
            try {
                $item['previous'] = $this->readValue($source, $companyId, $window);
            } catch (\Throwable) {
                $item['previous'] = null;
            }
        }
        if ($withSeries && $dated) {
            try {
                $item['series'] = $this->readSeries($source, $companyId, $now);
            } catch (\Throwable) {
                $item['series'] = null;
            }
        }

        return $item;
    }

    /** @return array<int, array{date: string, value: int|float}> one point per day, oldest first, missing days as 0 */
    private function readSeries(array $source, int $companyId, \DateTimeImmutable $now): array
    {
        $first = $now->modify('-' . (self::SERIES_DAYS - 1) . ' days')->setTime(0, 0, 0);
        $days = [];
        for ($offset = 0; $offset < self::SERIES_DAYS; ++$offset) {
            $days[] = $first->modify('+' . $offset . ' days');
        }

        if ('summary' === $source['aggregate'] && isset($source['seriesPath'], $source['seriesValue'])) {
            $buckets = $this->pathValue($this->readSummary($source, $companyId, [$first, $now->setTime(23, 59, 59)]), $source['seriesPath']);
            $byDay = [];
            foreach (is_array($buckets) ? $buckets : [] as $bucket) {
                if (is_array($bucket) && isset($bucket['key']) && is_numeric($bucket[$source['seriesValue']] ?? null)) {
                    $byDay[(string) $bucket['key']] = 0 + $bucket[$source['seriesValue']];
                }
            }

            return array_map(static fn (\DateTimeImmutable $day) => [
                'date' => $day->format('Y-m-d'),
                'value' => $byDay[$day->format('Y-m-d')] ?? 0,
            ], $days);
        }

        if ('count' !== $source['aggregate']) {
            throw new \UnexpectedValueException('Card without a daily series.');
        }

        return array_map(fn (\DateTimeImmutable $day) => [
            'date' => $day->format('Y-m-d'),
            'value' => $this->readValue($source, $companyId, [$day, $day->setTime(23, 59, 59)]),
        ], $days);
    }

    private function readValue(array $source, int $companyId, ?array $window): int|float|null
    {
        if ('count' === $source['aggregate']) {
            return $this->counter->count($source['resource'], $this->filters($source, $companyId, $window));
        }

        $value = $this->pathValue($this->readSummary($source, $companyId, $window), $source['path']);
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Summary value is not numeric.');
        }

        return 0 + $value;
    }

    private function readSummary(array $source, int $companyId, ?array $window): array
    {
        $filters = $this->filters($source, $companyId, $window);
        $filters['summary'] = $source['summary'];

        return $this->buildSummary($source, $filters);
    }

    private function filters(array $source, int $companyId, ?array $window): array
    {
        $filters = $source['filters'] ?? [];
        $filters[$source['companyFilter']] = sprintf('/people/%d', $companyId);
        if (null !== $window && isset($source['dateFilter'])) {
            $filters[$source['dateFilter']] = [
                'after' => $window[0]->format('Y-m-d H:i:s'),
                'before' => $window[1]->format('Y-m-d H:i:s'),
            ];
        }

        return $filters;
    }

    private function pathValue(array $summary, string $path): mixed
    {
        $value = $summary;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                throw new \UnexpectedValueException('Summary without ' . $path);
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /** @return string[] */
    private function cleanIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn ($id) => trim((string) $id), $ids),
            static fn (string $id) => '' !== $id
        )));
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
