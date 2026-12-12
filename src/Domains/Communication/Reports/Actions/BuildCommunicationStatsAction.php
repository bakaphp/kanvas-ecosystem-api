<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Number;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Analytics\Actions\BuildAnalyticsAction;
use Kanvas\Analytics\DataTransferObject\AnalyticsGroupBy;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Support\PeriodFormatter;
use Kanvas\Analytics\Support\Sql;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use Kanvas\Communication\Reports\Models\DailyStat;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;

/**
 * How a set of sends went, by the day each was sent: one row per delivery, so a message sent on two
 * channels counts twice. `sent` is what a provider took; every rate is over what it could apply to.
 *
 * A company's own report reads the daily totals; one narrowed to a person, an organization, a lead,
 * a teammate or a record, or read on another clock, counts the deliveries themselves.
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
     * The totals hold the company's own days, so another clock or a group of companies counts live.
     */
    private function readsTotals(AnalyticsRequest $request): bool
    {
        return $this->company instanceof Companies
            && $this->filter->readsFromTotals()
            && $request->timezone === AnalyticsRequest::timezoneFor([], $this->company);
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
     * Whole days on the company's clock. A campaign's range starts when it was made, mid-day, which
     * counts the same: none of its sends is older than the campaign.
     *
     * @return array{count: int, counts: array<string, int>, periods: list<array>, by_channel: list<array>}
     */
    private function fromTotals(AnalyticsRequest $request): array
    {
        $filter = $this->filter;
        $query = DailyStat::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->whereBetween('day', [
                $request->from->copy()->setTimezone($request->timezone)->toDateString(),
                $request->to->copy()->setTimezone($request->timezone)->toDateString(),
            ])
            ->when($filter->channel !== null, fn (Builder $q) => $q->where('channel', $filter->channel->value))
            ->when($filter->campaignId !== null, fn (Builder $q) => $q->where('lead_campaigns_id', $filter->campaignId))
            ->when($filter->campaignsOnly, fn (Builder $q) => $q->where('lead_campaigns_id', '>', 0));

        $sums = implode(', ', array_map(
            static fn (string $counter): string => 'SUM(' . Sql::identifier($counter) . ') as '
                . Sql::identifier($counter),
            DailyStat::COUNTERS
        ));
        // The day is already the company's date, so it is bucketed as it is.
        $period = PeriodFormatter::bucketExpression('day', $request->bucket, '+00:00');

        $periods = (clone $query)
            ->selectRaw($period['sql'] . ' as period, ' . $sums, $period['bindings'])
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->map(fn (DailyStat $row): array => [
                'period' => (string) $row->getAttribute('period'),
                ...$this->totalsOf($row),
            ])
            ->all();

        $channels = $query
            ->selectRaw('channel, ' . $sums)
            ->groupBy('channel')
            ->get()
            ->map(fn (DailyStat $row): array => ['key' => $row->channel, ...$this->totalsOf($row)])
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
    private function totalsOf(DailyStat $row): array
    {
        $counts = [];

        foreach (array_keys(DailyStat::counts()) as $key) {
            $counts[$key] = (int) $row->getAttribute($key);
        }

        return ['count' => (int) $row->getAttribute('total'), 'counts' => $counts];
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
     * The same length of time, ending where this one starts.
     */
    private function previousRequest(): AnalyticsRequest
    {
        $seconds = $this->request->from->diffInSeconds($this->request->to);

        return new AnalyticsRequest(
            from: $this->request->from->copy()->subSeconds((int) $seconds + 1),
            to: $this->request->from->copy()->subSecond(),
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
