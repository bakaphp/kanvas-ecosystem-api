<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Number;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Analytics\Actions\BuildAnalyticsAction;
use Kanvas\Analytics\DataTransferObject\AnalyticsGroupBy;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;

/**
 * How a set of sends went, by the day each was sent: one row per delivery, so a message sent on two
 * channels counts twice. `sent` is what a provider took; every rate is over what it could apply to.
 */
final class BuildCommunicationStatsAction
{
    private const array COUNTS = [
        'sent' => 'accepted_at',
        'delivered' => 'delivered_at',
        'opened' => 'opened_at',
        'clicked' => 'clicked_at',
        'bounced' => 'bounced_at',
        'complained' => 'complained_at',
        'unsubscribed' => 'unsubscribed_at',
    ];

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
     * @return array<string, mixed>
     */
    private function build(AnalyticsRequest $request): array
    {
        return new BuildAnalyticsAction(
            model: Delivery::class,
            app: $this->app,
            company: $this->company,
            request: $request,
            groupBys: ['by_status' => new AnalyticsGroupBy(column: 'status')],
            extraScopes: fn (Builder $query) => $query->matchingReport($this->filter),
            countColumns: self::COUNTS,
        )->execute();
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, int|float|null>
     */
    private function summarize(array $result): array
    {
        $counts = $result['counts'];
        $byStatus = array_column($result['by_status'], 'count', 'key');

        return [
            'total' => (int) $result['total'],
            ...$counts,
            'failed' => (int) ($byStatus[DeliveryStatusEnum::FAILED->value] ?? 0),
            'skipped' => (int) ($byStatus[DeliveryStatusEnum::SKIPPED->value] ?? 0),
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
