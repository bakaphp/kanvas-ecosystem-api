<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Number;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Actions\BuildAnalyticsAction;
use Kanvas\Analytics\DataTransferObject\AnalyticsGroupBy;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Support\PeriodFormatter;
use Kanvas\Analytics\Support\Sql;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use Kanvas\Communication\Reports\Models\DailyStat;
use Kanvas\Communication\Reports\Models\DailyStatChange;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;

/**
 * How a set of sends went, by the day each was sent: one row per delivery, so a message sent on two
 * channels counts twice. `sent` is what a provider took; every rate is over what it could apply to.
 *
 * A company's own report over whole days reads the daily totals; one narrowed to a person, an
 * organization, a lead, a teammate or a record, or read on another clock, counts the deliveries.
 */
final class BuildCommunicationStatsAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly Companies|CompanyScope $company,
        private readonly AnalyticsRequest $request,
        private readonly ReportFilter $filter,
        private readonly bool $comparePrevious = true
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $current = $this->build($this->request);

        return [
            'from' => $this->request->from->toDateString(),
            'to' => $this->request->to->toDateString(),
            ...$this->summarize($current),
            'by_channel' => array_map(
                fn (array $channel): array => ['channel' => $channel['key'], ...$this->summarize($channel)],
                $current['by_channel']
            ),
            'previous' => $this->comparePrevious ? $this->summarize($this->build($this->previousRequest())) : null,
            'periods' => array_map(
                fn (array $period): array => [
                    'period' => $period['period'],
                    'total' => $period['count'],
                    ...$period['counts'],
                ],
                $current['periods']
            ),
        ];
    }

    /**
     * @return array{count: int, counts: array<string, int>, periods: list<array>, by_channel: list<array>}
     */
    private function build(AnalyticsRequest $request): array
    {
        return $this->readsTotals($request) ? $this->fromTotals($request) : $this->fromDeliveries($request);
    }

    /**
     * The totals hold the company's own whole days. Another clock, a group of companies, or a range
     * that cuts a day counts live; a campaign's lifetime starts mid-day but none of its sends is older.
     */
    private function readsTotals(AnalyticsRequest $request): bool
    {
        if (! $this->company instanceof Companies
            || ! $this->filter->readsFromTotals()
            || $request->timezone !== AnalyticsRequest::timezoneFor([], $this->company)) {
            return false;
        }

        $from = $request->from->copy()->setTimezone($request->timezone);
        $to = $request->to->copy()->setTimezone($request->timezone);

        return $this->filter->campaignId !== null
            || ($from->eq($from->copy()->startOfDay()) && $to->format('H:i:s') === '23:59:59');
    }

    /**
     * @return array{count: int, counts: array<string, int>, periods: list<array>, by_channel: list<array>}
     */
    private function fromDeliveries(AnalyticsRequest $request): array
    {
        $result = new BuildAnalyticsAction(
            model: Delivery::class,
            app: $this->app,
            company: $this->company,
            request: $request,
            groupBys: ['by_channel' => new AnalyticsGroupBy(column: 'channel')],
            extraScopes: fn (Builder $query) => $query->matchingReport($this->filter),
            countColumns: DailyStat::counts(),
        )->execute();

        return [
            'count' => (int) $result['total'],
            'counts' => $result['counts'],
            'periods' => $result['periods'],
            'by_channel' => $result['by_channel'],
        ];
    }

    /**
     * The folded totals plus the changes not folded yet, for whole days on the company's clock.
     *
     * @return array{count: int, counts: array<string, int>, periods: list<array>, by_channel: list<array>}
     */
    private function fromTotals(AnalyticsRequest $request): array
    {
        $days = [
            $request->from->copy()->setTimezone($request->timezone)->toDateString(),
            $request->to->copy()->setTimezone($request->timezone)->toDateString(),
        ];
        $rows = fn (string $model) => $model::query()
            ->inReport($this->app->getId(), $this->company->getId(), $this->filter)
            ->whereBetween('day', $days)
            ->select(['day', 'channel', ...DailyStat::COUNTERS])
            ->toBase();
        $source = DB::connection('workflow')
            ->query()
            ->fromSub($rows(DailyStat::class)->unionAll($rows(DailyStatChange::class)), 'totals');

        $sums = implode(', ', array_map(
            static fn (string $counter): string => 'SUM(' . Sql::identifier($counter) . ') as '
                . Sql::identifier($counter),
            DailyStat::COUNTERS
        ));
        // The day is already the company's date, so it is bucketed as it is.
        $period = PeriodFormatter::bucketExpression('totals.day', $request->bucket, '+00:00');

        $periods = (clone $source)
            ->selectRaw($period['sql'] . ' as period, ' . $sums, $period['bindings'])
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->map(fn (object $row): array => ['period' => (string) $row->period, ...$this->totalsOf($row)])
            ->all();

        $channels = $source
            ->selectRaw('channel, ' . $sums)
            ->groupBy('channel')
            ->get()
            ->map(fn (object $row): array => ['key' => (string) $row->channel, ...$this->totalsOf($row)])
            ->sortByDesc('count')
            ->values()
            ->all();

        $counts = array_fill_keys(array_keys(DailyStat::counts()), 0);

        foreach ($periods as $period) {
            foreach ($period['counts'] as $key => $value) {
                $counts[$key] += $value;
            }
        }

        return [
            'count' => array_sum(array_column($periods, 'count')),
            'counts' => $counts,
            'periods' => $periods,
            'by_channel' => $channels,
        ];
    }

    /**
     * @return array{count: int, counts: array<string, int>}
     */
    private function totalsOf(object $row): array
    {
        $counts = [];

        foreach (array_keys(DailyStat::counts()) as $key) {
            $counts[$key] = (int) $row->{$key};
        }

        return ['count' => (int) $row->total, 'counts' => $counts];
    }

    /**
     * @param array{count: int, counts: array<string, int>} $result
     *
     * @return array<string, int|float|null>
     */
    private function summarize(array $result): array
    {
        $counts = $result['counts'];

        return [
            'total' => $result['count'],
            ...$counts,
            'delivery_rate' => self::rate($counts['delivered'], $counts['sent']),
            'open_rate' => self::rate($counts['opened'], $counts['delivered']),
            'click_rate' => self::rate($counts['clicked'], $counts['delivered']),
            'bounce_rate' => self::rate($counts['bounced'], $counts['sent']),
        ];
    }

    /**
     * The same number of days, ending the day before this one starts: counted in days, not seconds,
     * so a day with a clock change does not shift it by an hour.
     */
    private function previousRequest(): AnalyticsRequest
    {
        $from = $this->request->from->copy()->setTimezone($this->request->timezone)->startOfDay();
        $to = $this->request->to->copy()->setTimezone($this->request->timezone)->startOfDay();
        $days = (int) $from->diffInDays($to) + 1;

        return new AnalyticsRequest(
            from: $from->copy()->subDays($days),
            to: $from->copy()->subDay()->endOfDay(),
            bucket: $this->request->bucket,
            timezone: $this->request->timezone,
        );
    }

    /**
     * A percentage with two decimals; null when nothing could reach it, which a client shows as a dash.
     */
    private static function rate(int $part, int $whole): ?float
    {
        return Number::ratio($part * 100, $whole, 2);
    }
}
