<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\Models;

use BackedEnum;
use Baka\Traits\KanvasModelTrait;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\DataTransferObject\AnalyticsCount;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use RuntimeException;
use Throwable;

/**
 * How a company's sends went on one of its days, per channel and campaign (`lead_campaigns_id` 0 for
 * a send outside one), so a report sums a few rows instead of counting every delivery.
 *
 * A delivery write never touches these rows: it inserts its change as a new `DailyStatChange` in its
 * own transaction, because every send of a company and day would otherwise wait on one row, and two
 * of them deadlock. `fold()` moves the changes in every minute; a report reads both tables.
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
     * A MySQL named lock, held by the fold and the rebuild, the only two writers of this table. A cache
     * lock expires on its own; this one is held until released, however long a rebuild takes.
     */
    private const string LOCK = 'communication_daily_stats';

    private const int FOLD_BATCH = 5000;

    public $timestamps = false;

    protected $connection = 'workflow';

    protected $table = 'communication_daily_stats';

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
     * The rows of one company's report, in this table or in the changes not folded yet.
     */
    public function scopeInReport(
        Builder $query,
        int $appId,
        int $companyId,
        ReportFilter $filter
    ): Builder {
        return $query
            ->fromApp($appId)
            ->fromCompany($companyId)
            ->when($filter->channel !== null, fn (Builder $q) => $q->where('channel', $filter->channel->value))
            ->when($filter->campaignId !== null, fn (Builder $q) => $q->where('lead_campaigns_id', $filter->campaignId))
            ->when($filter->campaignsOnly, fn (Builder $q) => $q->where('lead_campaigns_id', '>', 0));
    }

    public static function recordCreated(Delivery $delivery): void
    {
        self::move($delivery, null, static fn (string $column): mixed => $delivery->getAttribute($column));
    }

    public static function recordUpdated(Delivery $delivery): void
    {
        self::move(
            $delivery,
            static fn (string $column): mixed => $delivery->getOriginal($column),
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
     * Adds the changes written so far into this table, and removes them.
     *
     * @return int the changes folded
     */
    public static function fold(): int
    {
        return (int) self::exclusively(static function (): int {
            $folded = 0;

            do {
                $batch = DB::connection('workflow')->transaction(static function (): int {
                    $ids = DailyStatChange::query()->orderBy('id')->limit(self::FOLD_BATCH)->pluck('id')->all();

                    if ($ids !== []) {
                        self::addChanges($ids);
                        DailyStatChange::query()->whereKey($ids)->delete();
                    }

                    return count($ids);
                });

                $folded += $batch;
            } while ($batch === self::FOLD_BATCH);

            return $folded;
        });
    }

    /**
     * Recounts a company's rows from its deliveries. The recount, and the changes it already covers,
     * are read from one snapshot, without locking a delivery: a send being accepted never waits on it.
     */
    public static function rebuildCompany(int $companyId): void
    {
        self::exclusively(static function () use ($companyId): void {
            $db = DB::connection('workflow');

            // One snapshot for both reads. Only settable outside a transaction (a test's own).
            if ($db->transactionLevel() === 0) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            $db->transaction(static function () use ($db, $companyId): void {
                $covered = DailyStatChange::query()->where('companies_id', $companyId)->pluck('id')->all();
                $rows = self::recount($companyId);

                self::query()->where('companies_id', $companyId)->delete();

                foreach (array_chunk($covered, self::FOLD_BATCH) as $ids) {
                    DailyStatChange::query()->whereKey($ids)->delete();
                }

                foreach (array_chunk($rows, 1000) as $chunk) {
                    $db->table('communication_daily_stats')->insert($chunk);
                }
            });
        });
    }

    /**
     * On the write connection: a named lock belongs to one MySQL session.
     */
    private static function exclusively(Closure $work): mixed
    {
        $db = DB::connection('workflow');

        if ((int) $db->selectOne('SELECT GET_LOCK(?, 60) AS acquired', [self::LOCK], false)->acquired !== 1) {
            throw new RuntimeException('The daily totals are being folded or rebuilt; try again.');
        }

        try {
            return $work();
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?)', [self::LOCK], false);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function recount(int $companyId): array
    {
        $selects = ['COUNT(*) as `total`'];
        $bindings = [];

        foreach (self::counts() as $key => $count) {
            $condition = $count->condition('d');
            $selects[] = 'COUNT(CASE WHEN ' . $condition['sql'] . ' THEN 1 END) as `' . $key . '`';
            $bindings = [...$bindings, ...$condition['bindings']];
        }

        $campaign = 'COALESCE(r.lead_campaigns_id, 0)';
        $now = now();

        $rows = DB::connection('workflow')->select(
            'SELECT d.apps_id, d.companies_id, d.stats_day as day, d.channel, ' . $campaign . ' as lead_campaigns_id, '
            . implode(', ', $selects)
            . ' FROM communication_deliveries d LEFT JOIN communication_requests r ON r.id = d.request_id'
            . ' WHERE d.companies_id = ? AND d.is_deleted = 0 AND d.stats_day IS NOT NULL'
            . ' GROUP BY d.apps_id, d.companies_id, d.stats_day, d.channel, ' . $campaign,
            [...$bindings, $companyId]
        );

        return array_map(static fn (object $row): array => [...(array) $row, 'updated_at' => $now], $rows);
    }

    /**
     * @param list<int> $ids
     */
    private static function addChanges(array $ids): void
    {
        $columns = implode(', ', self::COUNTERS);
        $sums = implode(', ', array_map(static fn (string $counter): string => "SUM({$counter})", self::COUNTERS));
        $increments = implode(', ', array_map(
            static fn (string $counter): string => "{$counter} = {$counter} + VALUES({$counter})",
            self::COUNTERS
        ));
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        // Only the fold writes these rows, under the lock, so nothing else waits on this upsert.
        DB::connection('workflow')->statement(
            'INSERT INTO communication_daily_stats (apps_id, companies_id, day, channel, lead_campaigns_id, '
            . $columns . ', updated_at) '
            . 'SELECT apps_id, companies_id, day, channel, lead_campaigns_id, ' . $sums . ', ? '
            . 'FROM communication_daily_stat_changes WHERE id IN (' . $placeholders . ') '
            . 'GROUP BY apps_id, companies_id, day, channel, lead_campaigns_id '
            . 'ON DUPLICATE KEY UPDATE ' . $increments . ', updated_at = VALUES(updated_at)',
            [now(), ...$ids]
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
     * @return array{bucket: array<string, int|string>, counters: list<int>}|null
     */
    private static function share(Delivery $delivery, Closure $read): ?array
    {
        $day = $read('stats_day');

        if ($day === null || (int) $read('is_deleted') === 1) {
            return null;
        }

        $channel = $read('channel');

        return [
            'bucket' => [
                'apps_id' => (int) $read('apps_id'),
                'companies_id' => (int) $read('companies_id'),
                'day' => $day instanceof CarbonInterface ? $day->toDateString() : (string) $day,
                'channel' => $channel instanceof BackedEnum ? $channel->value : (string) $channel,
                'lead_campaigns_id' => (int) ($delivery->request?->lead_campaigns_id ?? 0),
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
     * Best effort, in a savepoint of the delivery's own transaction: a report must never undo the send
     * or the provider event that wrote it, and with it what follows (an unsubscribe reaching the
     * person, an opt-out saved on the phone). A lost change is repaired by the rebuild.
     *
     * @param array<string, int|string> $bucket
     * @param list<int> $counters in COUNTERS order
     */
    private static function add(array $bucket, array $counters): void
    {
        if (array_filter($counters) === []) {
            return;
        }

        try {
            DB::connection('workflow')->transaction(static fn () => DB::connection('workflow')
                ->table('communication_daily_stat_changes')
                ->insert([
                    ...$bucket,
                    ...array_combine(self::COUNTERS, $counters),
                    'updated_at' => now(),
                ]));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
