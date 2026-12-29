<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Usage\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Usage\Enums\MeetingUsageKindEnum;
use Kanvas\HumanResources\Meetings\Usage\Models\MeetingUsage;

class MeetingUsageService
{
    /**
     * What one company's meetings cost between two moments, one row per agent kind, a kind with no
     * run included. Always one app and one company, by id: nobody's key widens it.
     *
     * `cost_usd` adds up the runs that have a price; `unpriced_runs` says how many do not, so a
     * total is never read as complete when it is not.
     *
     * @return list<array{agent_kind: string, runs: int, input_tokens: int, output_tokens: int, audio_minutes: float, cost_usd: float, unpriced_runs: int}>
     */
    public function totals(
        AppInterface $app,
        CompanyInterface $company,
        ?Carbon $from = null,
        ?Carbon $to = null
    ): array {
        $rows = MeetingUsage::query()
            ->where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('created_at', '<=', $to))
            ->groupBy('agent_kind')
            ->selectRaw('agent_kind as kind')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('COALESCE(SUM(audio_seconds), 0) as audio_seconds')
            ->selectRaw('COALESCE(SUM(cost_usd), 0) as cost_usd')
            ->selectRaw('SUM(cost_usd IS NULL) as unpriced_runs')
            ->toBase()
            ->get()
            ->keyBy('kind');

        return array_map(
            static function (MeetingUsageKindEnum $kind) use ($rows): array {
                $row = $rows->get($kind->value);

                return [
                    'agent_kind' => $kind->value,
                    'runs' => (int) ($row->runs ?? 0),
                    'input_tokens' => (int) ($row->input_tokens ?? 0),
                    'output_tokens' => (int) ($row->output_tokens ?? 0),
                    'audio_minutes' => round((float) ($row->audio_seconds ?? 0) / 60, 3),
                    'cost_usd' => round((float) ($row->cost_usd ?? 0), 6),
                    'unpriced_runs' => (int) ($row->unpriced_runs ?? 0),
                ];
            },
            MeetingUsageKindEnum::cases(),
        );
    }
}
