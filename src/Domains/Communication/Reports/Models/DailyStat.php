<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\Models;

use BackedEnum;
use Baka\Traits\KanvasModelTrait;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\DataTransferObject\AnalyticsCount;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;

/**
 * How a company's sends went on one of its days, per channel and campaign (`lead_campaigns_id` 0 for
 * a send outside one). Kept up to date in the same transaction as each delivery write, so a report
 * sums a few rows instead of counting every delivery. `communication:rebuild-daily-stats` recounts it.
 *
 * @property int $apps_id
 * @property int $companies_id
 * @property string $day
 * @property string $channel
 * @property int $lead_campaigns_id
 */
class DailyStat extends Model
{
    use KanvasModelTrait;

    protected $connection = 'workflow';

    protected $table = 'communication_daily_stats';

    public $timestamps = false;

    public const array COUNTERS = [
        'total',
        'sent',
        'delivered',
        'opened',
        'clicked',
        'bounced',
        'complained',
        'unsubscribed',
        'failed',
        'skipped',
    ];

    /**
     * What each counter counts on a delivery, beside `total`. A failure the provider reported after
     * taking the message is a bounce, so `failed` is only what never left.
     *
     * @return array<string, AnalyticsCount>
     */
    public static function counts(): array
    {
        return [
            'sent' => new AnalyticsCount('accepted_at'),
            'delivered' => new AnalyticsCount('delivered_at'),
            'opened' => new AnalyticsCount('opened_at'),
            'clicked' => new AnalyticsCount('clicked_at'),
            'bounced' => new AnalyticsCount('bounced_at'),
            'complained' => new AnalyticsCount('complained_at'),
            'unsubscribed' => new AnalyticsCount('unsubscribed_at'),
            'failed' => new AnalyticsCount('status', DeliveryStatusEnum::FAILED->value, ['bounced_at']),
            'skipped' => new AnalyticsCount('status', DeliveryStatusEnum::SKIPPED->value),
        ];
    }

    /**
     * Recounts a company's rows from its deliveries, replacing what was there. The same definitions as
     * the running totals (`counts()`), read as SQL.
     */
    public static function rebuildCompany(int $companyId): void
    {
        $selects = ['COUNT(*)'];
        $bindings = [];

        foreach (self::counts() as $count) {
            $condition = $count->condition('d');
            $selects[] = 'COUNT(CASE WHEN ' . $condition['sql'] . ' THEN 1 END)';
            $bindings = [...$bindings, ...$condition['bindings']];
        }

        $campaign = 'COALESCE(r.lead_campaigns_id, 0)';

        DB::connection('workflow')->transaction(function () use ($companyId, $selects, $bindings, $campaign): void {
            DB::connection('workflow')->table('communication_daily_stats')->where('companies_id', $companyId)->delete();

            DB::connection('workflow')->statement(
                'INSERT INTO communication_daily_stats (apps_id, companies_id, day, channel, lead_campaigns_id, '
                . implode(', ', self::COUNTERS) . ', updated_at) '
                . 'SELECT d.apps_id, d.companies_id, d.stats_day, d.channel, ' . $campaign . ', '
                . implode(', ', $selects) . ', ? '
                . 'FROM communication_deliveries d LEFT JOIN communication_requests r ON r.id = d.request_id '
                . 'WHERE d.companies_id = ? AND d.is_deleted = 0 AND d.stats_day IS NOT NULL '
                . 'GROUP BY d.apps_id, d.companies_id, d.stats_day, d.channel, ' . $campaign,
                [...$bindings, now(), $companyId]
            );
        });
    }

    /**
     * Moves the delivery's share from what it was before this save to what it is now.
     */
    public static function recordSave(Delivery $delivery): void
    {
        self::move(
            $delivery,
            $delivery->wasRecentlyCreated ? null : static fn (string $column): mixed => $delivery->getOriginal($column),
            static fn (string $column): mixed => $delivery->getAttribute($column)
        );
    }

    /**
     * For a write that bypasses the model (a conditional query update): the delivery as loaded, and the
     * columns that write sets.
     *
     * @param array<string, mixed> $changes
     */
    public static function recordUpdate(Delivery $delivery, array $changes): void
    {
        self::move(
            $delivery,
            static fn (string $column): mixed => $delivery->getAttribute($column),
            static fn (string $column): mixed => array_key_exists($column, $changes)
                ? $changes[$column]
                : $delivery->getAttribute($column)
        );
    }

    /**
     * @param (Closure(string): mixed)|null $before
     * @param Closure(string): mixed $after
     */
    private static function move(Delivery $delivery, ?Closure $before, Closure $after): void
    {
        $from = $before !== null ? self::share($delivery, $before) : null;
        $to = self::share($delivery, $after);

        if ($from !== null && $to !== null && $from['bucket'] === $to['bucket']) {
            self::add($to['bucket'], array_map(
                static fn (int $now, int $was): int => $now - $was,
                $to['counters'],
                $from['counters']
            ));

            return;
        }

        if ($from !== null) {
            self::add($from['bucket'], array_map(static fn (int $count): int => -$count, $from['counters']));
        }

        if ($to !== null) {
            self::add($to['bucket'], $to['counters']);
        }
    }

    /**
     * Null for a delivery no report counts: soft-deleted, or older than the totals (no `stats_day`,
     * left to the rebuild).
     *
     * @param Closure(string): mixed $read
     *
     * @return array{bucket: list<int|string>, counters: list<int>}|null
     */
    private static function share(Delivery $delivery, Closure $read): ?array
    {
        $day = $read('stats_day');

        if ($day === null || (int) $read('is_deleted') === 1) {
            return null;
        }

        $channel = $read('channel');
        $channel = $channel instanceof BackedEnum ? $channel->value : (string) $channel;

        return [
            'bucket' => [
                (int) $read('apps_id'),
                (int) $read('companies_id'),
                $day instanceof CarbonInterface ? $day->toDateString() : (string) $day,
                $channel,
                (int) ($delivery->request?->lead_campaigns_id ?? 0),
            ],
            'counters' => [
                1,
                ...array_values(array_map(
                    static fn (AnalyticsCount $count): int => (int) $count->matches($read),
                    self::counts()
                )),
            ],
        ];
    }

    /**
     * @param list<int|string> $bucket
     * @param list<int> $counters in COUNTERS order
     */
    private static function add(array $bucket, array $counters): void
    {
        if (array_filter($counters) === []) {
            return;
        }

        $columns = implode(', ', self::COUNTERS);
        $placeholders = implode(', ', array_fill(0, count(self::COUNTERS), '?'));
        $increments = implode(', ', array_map(
            static fn (string $counter): string => "{$counter} = {$counter} + VALUES({$counter})",
            self::COUNTERS
        ));

        DB::connection('workflow')->statement(
            'INSERT INTO communication_daily_stats (apps_id, companies_id, day, channel, lead_campaigns_id, '
            . $columns . ', updated_at) VALUES (?, ?, ?, ?, ?, ' . $placeholders . ', ?) '
            . 'ON DUPLICATE KEY UPDATE ' . $increments . ', updated_at = VALUES(updated_at)',
            [...$bucket, ...$counters, now()]
        );
    }
}
