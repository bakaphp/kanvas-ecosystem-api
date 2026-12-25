<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\DataTransferObject;

use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;

final readonly class UnsentFirstMessageReport
{
    /**
     * @param Collection<int, UnsentFirstMessage> $unsent
     * @param array<int, int> $sent leads that got their message, by company id
     * @param array<int, array<string, int>> $notActive leads left out for their status, by company id
     * @param array<int, array{dealer: string, leads: int}> $aiOff dealers left out whole, by company id
     */
    public function __construct(
        public int $days,
        public Collection $unsent,
        public array $sent,
        public array $notActive,
        public array $aiOff = [],
    ) {
    }

    public function forCompany(Companies $company): self
    {
        $only = [$company->getId() => true];

        return new self(
            days: $this->days,
            unsent: $this->unsent
                ->filter(fn (UnsentFirstMessage $row): bool => (int) $row->lead->companies_id === $company->getId())
                ->values(),
            sent: array_intersect_key($this->sent, $only),
            notActive: array_intersect_key($this->notActive, $only),
            aiOff: array_intersect_key($this->aiOff, $only),
        );
    }

    /**
     * The leads worth a look: a dealer that never set first messages up buries the rest.
     *
     * @return Collection<int, UnsentFirstMessage>
     */
    public function rows(): Collection
    {
        return $this->unsent
            ->filter(fn (UnsentFirstMessage $row): bool => $row->configured)
            ->sortBy(fn (UnsentFirstMessage $row): string => $row->reason)
            ->values();
    }

    /**
     * @return Collection<int, Companies>
     */
    public function companies(): Collection
    {
        return $this->rows()
            ->map(fn (UnsentFirstMessage $row): Companies => $row->lead->company)
            ->unique(fn (Companies $company): int => $company->getId())
            ->values();
    }

    public function totalSent(): int
    {
        return array_sum($this->sent);
    }

    public function aiOffByDealer(): string
    {
        return implode(', ', array_map(
            fn (array $dealer): string => $dealer['dealer'] . ' ' . $dealer['leads'],
            $this->aiOff
        ));
    }

    /**
     * @return array<string, int> status name => leads, most first
     */
    public function notActiveByStatus(): array
    {
        $totals = [];
        foreach ($this->notActive as $statuses) {
            foreach ($statuses as $status => $count) {
                $totals[$status] = ($totals[$status] ?? 0) + $count;
            }
        }
        arsort($totals);

        return $totals;
    }

    /**
     * @return list<array{count: int, reason: string, came_by: string, old_in_crm: int, crm_date_unknown: int}>
     */
    public function byReason(): array
    {
        return $this->unsent
            ->groupBy(fn (UnsentFirstMessage $row): string => $row->reason)
            ->sortByDesc(fn (Collection $rows): int => $rows->count())
            ->map(fn (Collection $rows, string $reason): array => [
                'count' => $rows->count(),
                'reason' => $reason,
                'came_by' => $rows
                    ->countBy(fn (UnsentFirstMessage $row): string => $row->cameBy)
                    ->map(fn (int $count, string $cameBy): string => $cameBy . ' ' . $count)
                    ->implode(', '),
                'old_in_crm' => $rows->filter(fn (UnsentFirstMessage $row): bool => $row->isOldInCrm())->count(),
                'crm_date_unknown' => $rows->whereNull('crmCreatedAt')->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{dealer: string, not_sent: int, total: int, top_reason: string}>
     */
    public function byDealer(): array
    {
        return $this->rows()
            ->groupBy(fn (UnsentFirstMessage $row): int => (int) $row->lead->companies_id)
            ->sortByDesc(fn (Collection $rows): int => $rows->count())
            ->map(fn (Collection $rows, int $companyId): array => [
                'dealer' => (string) $rows->first()->lead->company->name,
                'not_sent' => $rows->count(),
                'total' => $rows->count() + ($this->sent[$companyId] ?? 0),
                'top_reason' => (string) $rows
                    ->countBy(fn (UnsentFirstMessage $row): string => $row->reason)
                    ->sortDesc()
                    ->keys()
                    ->first(),
            ])
            ->values()
            ->all();
    }
}
