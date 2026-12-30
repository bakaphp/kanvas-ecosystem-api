<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResolutionTimingEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;

final class HandoffReportService
{
    /**
     * How each person answered the handoffs generated for them in a period, one row per person. A
     * handoff counts for the lead owner it was generated for, whoever closed it. A stage nobody
     * marked is not counted as reached, so `acknowledged` can be lower than `resolved`.
     *
     * @return Collection<int, Handoff> rows carrying only `users_id` and the totals
     */
    public static function byOwner(
        AppInterface $app,
        CompanyInterface $company,
        CarbonInterface $from,
        CarbonInterface $to,
        ?int $usersId = null,
    ): Collection {
        // A count over a column that is empty in every row sums to null, not to zero.
        $counts = collect([
            'open' => 'open_key IS NOT NULL',
            'overdue' => 'open_key IS NOT NULL AND due_at < ?',
            'acknowledged' => 'acknowledged_at IS NOT NULL',
            'action_taken' => 'action_taken_at IS NOT NULL',
            'resolved' => 'resolved_at IS NOT NULL',
            'resolved_on_time' => "resolution_timing = '" . HandoffResolutionTimingEnum::ON_TIME->value . "'",
            'resolved_late' => "resolution_timing = '" . HandoffResolutionTimingEnum::LATE->value . "'",
            'cancelled' => 'cancelled_at IS NOT NULL',
            'escalated' => 'escalated_at IS NOT NULL',
            'need_met' => 'need_met = 1',
            'need_unmet' => 'need_met = 0',
        ])->map(fn (string $condition, string $name): string => "COALESCE(SUM({$condition}), 0) AS {$name}");

        return Handoff::query()
            ->fromApp($app)
            // By id: under an app key with no branch, the scope widens a company model to every company.
            ->fromCompany((int) $company->getId())
            ->notDeleted()
            ->whereBetween('created_at', [$from, $to])
            ->when($usersId !== null, fn ($query) => $query->where('users_id', $usersId))
            ->groupBy('users_id')
            ->orderByDesc('total')
            ->selectRaw(implode(', ', [
                'users_id',
                'COUNT(*) AS total',
                ...$counts->values(),
                'ROUND(AVG(TIMESTAMPDIFF(MINUTE, created_at, acknowledged_at))) AS average_minutes_to_acknowledge',
                'ROUND(AVG(TIMESTAMPDIFF(MINUTE, created_at, resolved_at))) AS average_minutes_to_resolve',
                'ROUND(AVG(late_by_minutes)) AS average_late_by_minutes',
            ]), [now()])
            // The model casts it to a boolean, and here it is a count.
            ->withCasts(['need_met' => 'int'])
            ->get()
            ->toBase();
    }
}
