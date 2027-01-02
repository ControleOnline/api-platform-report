<?php

/*
 * Value of one dashboard card for a company and period (app-community#2253).
 * `GET /report/dashboard/summary?companyId=1&period=today&cards=closed-sales,open-orders&timezone=America/Sao_Paulo`
 * answers every requested card at once; `summary` carries the company, period, time zone,
 * `updatedAt` and the catalog version. `status` is ok, error or unavailable (card removed); `error` is a
 * code the app translates (`load_failed`, `card_unavailable`).
 * `series=closed-sales` adds the daily values of the last days and `compare=1` adds `previous`, the value
 * of the previous window, for the widget chart and variation.
 */

namespace ControleOnline\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ControleOnline\State\ReportDashboardSummaryProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/report/dashboard/summary',
            provider: ReportDashboardSummaryProvider::class,
            security: "is_granted('ROLE_HUMAN')",
            paginationEnabled: false,
        ),
    ],
    formats: ['jsonld', 'json'],
    normalizationContext: ['groups' => ['report_dashboard_value:read']]
)]
class ReportDashboardValue
{
    #[ApiProperty(identifier: true)]
    #[Groups(['report_dashboard_value:read'])]
    public string $id = '';

    #[Groups(['report_dashboard_value:read'])]
    public string $status = 'ok';

    #[Groups(['report_dashboard_value:read'])]
    public int|float|null $value = null;

    #[Groups(['report_dashboard_value:read'])]
    public int|float|null $previous = null;

    /** @var array<int, array{date: string, value: int|float}>|null */
    #[Groups(['report_dashboard_value:read'])]
    public ?array $series = null;

    #[Groups(['report_dashboard_value:read'])]
    public ?string $format = null;

    #[Groups(['report_dashboard_value:read'])]
    public ?string $period = null;

    #[Groups(['report_dashboard_value:read'])]
    public string $updatedAt = '';

    #[Groups(['report_dashboard_value:read'])]
    public ?string $error = null;

    public static function fromArray(array $data): self
    {
        $item = new self();
        $item->id = (string) ($data['id'] ?? '');
        $item->status = (string) ($data['status'] ?? 'ok');
        $item->value = $data['value'] ?? null;
        $item->previous = $data['previous'] ?? null;
        $item->series = isset($data['series']) && is_array($data['series']) ? array_values($data['series']) : null;
        $item->format = isset($data['format']) ? (string) $data['format'] : null;
        $item->period = isset($data['period']) ? (string) $data['period'] : null;
        $item->updatedAt = (string) ($data['updatedAt'] ?? '');
        $item->error = isset($data['error']) ? (string) $data['error'] : null;

        return $item;
    }

    public function getId(): string
    {
        return $this->id;
    }
}
