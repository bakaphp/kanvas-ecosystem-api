<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Support\Services;

use Illuminate\Database\Eloquent\Builder;

/**
 * How many documents sit at each status and what they add up to, for the totals above a list. One row per
 * status and currency: amounts in different currencies are never added together. A status with no document
 * has no row.
 *
 * The caller scopes the query to one app and one company, by id: a total must never cross tenants.
 */
class DocumentStatusTotalsService
{
    /**
     * @param list<string> $statusOrder the statuses in the order a person reads them
     *
     * @return list<array{status: string, currency: string, count: int, total: string}>
     */
    public function summarize(
        Builder $documents,
        string $statusColumn,
        string $totalColumn,
        array $statusOrder
    ): array {
        $position = array_flip($statusOrder);

        return $documents
            ->toBase()
            ->selectRaw("{$statusColumn} AS status, currency, COUNT(*) AS documents, SUM({$totalColumn}) AS total")
            ->groupBy($statusColumn, 'currency')
            ->get()
            ->sortBy(static fn (object $row): array => [$position[$row->status] ?? PHP_INT_MAX, $row->currency])
            ->map(static fn (object $row): array => [
                'status' => $row->status,
                'currency' => $row->currency,
                'count' => (int) $row->documents,
                'total' => (string) $row->total,
            ])
            ->values()
            ->all();
    }
}
