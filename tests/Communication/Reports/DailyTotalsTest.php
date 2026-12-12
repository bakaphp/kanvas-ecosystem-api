<?php

declare(strict_types=1);

namespace Tests\Communication\Reports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Messages\Actions\RecordDeliveryEventAction;
use Kanvas\Communication\Messages\Actions\RetryDeliveryAction;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\Models\DailyStat;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

/**
 * The totals are kept one save at a time; a recount from the deliveries must land on the same rows.
 */
final class DailyTotalsTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useFakeProvider();
        $this->defaultSmsConnection();
    }

    public function testTheRunningTotalsMatchARecountWhateverOrderTheEventsCameIn(): void
    {
        $opened = $this->send('+18095550701');
        $this->report($opened, DeliveryStatusEnum::READ, 'read', '2026-12-01 10:05:00');
        $this->report($opened, DeliveryStatusEnum::DELIVERED, 'delivered', '2026-12-01 10:00:00');
        $this->report($opened, DeliveryStatusEnum::READ, 'read', '2026-12-01 10:05:00');

        $clicked = $this->send('+18095550702');
        $this->report($clicked, DeliveryStatusEnum::READ, 'clicked', '2026-12-01 11:00:00');

        $retried = $this->send('+18095550703');
        $retried->forceFill(['accepted_at' => null])->saveOrFail();
        $retried->finishWithoutSending(DeliveryStatusEnum::FAILED, 'no_connection');
        new RetryDeliveryAction($retried->refresh())->execute();

        $bounced = $this->send('+18095550704');
        $this->report($bounced, DeliveryStatusEnum::FAILED, 'failed', '2026-12-01 10:01:00');

        $skipped = $this->send('+18095550705');
        $skipped->forceFill(['accepted_at' => null])->saveOrFail();
        $skipped->finishWithoutSending(DeliveryStatusEnum::SKIPPED, 'opted_out');

        $running = $this->rows();
        DailyStat::rebuildCompany($this->currentCompany()->getId());

        $this->assertSame($running, $this->rows());
        $this->assertSame(5, array_sum(array_column($running, 'total')));
        $this->assertSame(1, array_sum(array_column($running, 'bounced')));
        $this->assertSame(1, array_sum(array_column($running, 'skipped')));
    }

    public function testASoftDeletedDeliveryLeavesTheTotals(): void
    {
        $delivery = $this->send('+18095550706');
        $delivery->forceFill(['is_deleted' => 1])->saveOrFail();

        $this->assertSame(0, array_sum(array_column($this->rows(), 'total')));
    }

    public function testTheRebuildDatesDeliveriesOlderThanTheTotalsAndCanRunTwice(): void
    {
        $delivery = $this->send('+18095550707');
        Delivery::query()->whereKey($delivery->getKey())->toBase()->update(['stats_day' => null]);
        DailyStat::query()->where('companies_id', $this->currentCompany()->getId())->delete();

        $command = ['--company' => $this->currentCompany()->getId()];
        $this->artisan('communication:rebuild-daily-stats', $command)->assertSuccessful();
        $this->artisan('communication:rebuild-daily-stats', $command)->assertSuccessful();

        $this->assertNotNull($delivery->refresh()->stats_day);
        $this->assertSame(1, array_sum(array_column($this->rows(), 'total')));
    }

    private function send(string $cellphone): Delivery
    {
        return $this->communication()
            ->send($this->personWithCellphone($cellphone), 'Hello', channels: ['sms'])
            ->delivery(ChannelTypeEnum::SMS);
    }

    private function report(
        Delivery $delivery,
        DeliveryStatusEnum $status,
        string $providerStatus,
        string $at
    ): void {
        new RecordDeliveryEventAction(
            delivery: $delivery,
            status: $status,
            providerStatus: $providerStatus,
            occurredAt: Carbon::parse($at)
        )->execute();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return DailyStat::query()
            ->where('companies_id', $this->currentCompany()->getId())
            ->orderBy('day')
            ->orderBy('channel')
            ->orderBy('lead_campaigns_id')
            ->get(['day', 'channel', 'lead_campaigns_id', ...DailyStat::COUNTERS])
            ->map(fn (DailyStat $row): array => array_map(
                fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value,
                $row->getAttributes()
            ))
            ->all();
    }
}
