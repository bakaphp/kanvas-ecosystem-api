<?php

declare(strict_types=1);

namespace Tests\Insurance;

use Kanvas\Insurance\Actions\BuildInsurancePaymentReportAction;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Souk\Payments\Support\AzulTimestamp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BuildInsurancePaymentReportActionTest extends TestCase
{
    #[DataProvider('stamps')]
    public function testAzulLocalTimeIsReportedAsTheSameInstantInUtc(string $stamped, ?string $expected): void
    {
        $payment = new Payments();
        $payment->metadata = ['data' => ['datetime' => $stamped]];

        $report = new BuildInsurancePaymentReportAction(new Order(), $payment)->execute();

        $this->assertSame($expected, $report->transactedAt);
    }

    public static function stamps(): array
    {
        return [
            'morning in Santo Domingo is UTC plus four' => ['20261218103000', '2026-12-18T14:30:00.000Z'],
            'late evening rolls into the next UTC day' => ['20261218223000', '2026-12-19T02:30:00.000Z'],
            'an iso string passes through' => ['2026-12-18T14:30:00Z', '2026-12-18T14:30:00.000Z'],
            'a bogus calendar date is refused' => ['20261399103000', null],
            'nothing stamped' => ['', null],
        ];
    }

    public function testTheSharedHelperReadsDominicanLocalTime(): void
    {
        $this->assertSame('2026-12-18 14:30:00', AzulTimestamp::toUtc('20261218103000')?->format('Y-m-d H:i:s'));
        $this->assertNull(AzulTimestamp::toUtc('not-a-date'));
    }

    public function testAnInstallmentReportCarriesItsOwnAmount(): void
    {
        $payment = new Payments();
        $payment->metadata = [];

        $report = new BuildInsurancePaymentReportAction(new Order(), $payment, amount: 99.5)->execute();

        $this->assertSame(99.5, $report->amount);
    }
}
