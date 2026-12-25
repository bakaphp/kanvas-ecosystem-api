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
     * @param Collection<int, RunningResponseClock> $clocksRunning
     * @param array<int, int> $clocksStopped leads whose CRM knows they were answered, by company id
     */
    public function __construct(
        public int $days,
        public Collection $unsent,
        public array $sent,
        public array $notActive,
        public Collection $clocksRunning = new Collection(),
        public array $clocksStopped = [],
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
            clocksRunning: $this->clocksRunning
                ->filter(fn (RunningResponseClock $row): bool => (int) $row->lead->companies_id === $company->getId())
                ->values(),
            clocksStopped: array_intersect_key($this->clocksStopped, $only),
        );
    }

    /**
     * The leads worth a look, those to review first: a dealer that never set first messages up buries
     * the rest.
     *
     * @return Collection<int, UnsentFirstMessage>
     */
    public function rows(): Collection
    {
        return $this->unsent
            ->filter(fn (UnsentFirstMessage $row): bool => $row->configured)
            ->sortBy(fn (UnsentFirstMessage $row): string => ($row->needsReview ? '0' : '1') . $row->reason)
            ->values();
    }

    /**
     * The dealers with something to look at.
     *
     * @return Collection<int, Companies>
     */
    public function companies(): Collection
    {
        return $this->rows()
            ->concat($this->clocksRunning)
            ->map(fn (UnsentFirstMessage|RunningResponseClock $row): Companies => $row->lead->company)
            ->unique(fn (Companies $company): int => $company->getId())
            ->values();
    }

    public function totalToReview(): int
    {
        return $this->rows()->filter(fn (UnsentFirstMessage $row): bool => $row->needsReview)->count();
    }

    public function totalSent(): int
    {
        return array_sum($this->sent);
    }

    public function totalClocksStopped(): int
    {
        return array_sum($this->clocksStopped);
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
     * @return list<array{dealer: string, not_sent: int, total: int, top_reason: string, clock_not_stopped: int}>
     */
    public function byDealer(): array
    {
        $unsent = $this->rows()->groupBy(fn (UnsentFirstMessage $row): int => (int) $row->lead->companies_id);
        $running = $this->clocksRunning->countBy(
            fn (RunningResponseClock $row): int => (int) $row->lead->companies_id
        );

        return $this->companies()
            ->map(function (Companies $company) use ($unsent, $running): array {
                $rows = $unsent->get($company->getId(), new Collection());

                return [
                    'dealer' => (string) $company->name,
                    'not_sent' => $rows->count(),
                    'total' => $rows->count() + ($this->sent[$company->getId()] ?? 0),
                    'top_reason' => (string) $rows
                        ->countBy(fn (UnsentFirstMessage $row): string => $row->reason)
                        ->sortDesc()
                        ->keys()
                        ->first(),
                    'clock_not_stopped' => $running->get($company->getId(), 0),
                ];
            })
            ->sortByDesc('not_sent')
            ->values()
            ->all();
    }
}
