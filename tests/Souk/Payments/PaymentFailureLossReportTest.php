<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Actions\BuildPaymentFailureLossReportAction;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureSummaryFilter;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Users\Models\Users;
use Tests\Souk\Payments\Support\CreatesPayments;
use Tests\TestCase;

final class PaymentFailureLossReportTest extends TestCase
{
    use CreatesPayments;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    public function testSplitsFailuresAndRealLossesByWhoIsResponsible(): void
    {
        $merchant = $this->createUser();
        $recovered = $this->createUser();
        $lost = $this->createUser();
        $lateRetry = $this->createUser();
        $paidFirstTime = $this->createUser();
        $start = Carbon::parse('2026-11-02 10:00:00');

        $this->failed(
            $merchant,
            $recovered,
            $start,
            PaymentFailureSourceEnum::ISSUER,
            PaymentFailureReasonEnum::CARD_DECLINED
        );
        $this->paid($merchant, $recovered, $start->copy()->addMinutes(5));
        $this->failed(
            $merchant,
            $lost,
            $start,
            PaymentFailureSourceEnum::ISSUER,
            PaymentFailureReasonEnum::CARD_DECLINED
        );
        $this->failed(
            $merchant,
            $lost,
            $start->copy()->addMinutes(2),
            PaymentFailureSourceEnum::ISSUER,
            PaymentFailureReasonEnum::INSUFFICIENT_FUNDS,
            amount: 500.00
        );
        $this->failed(
            $merchant,
            $lateRetry,
            $start,
            PaymentFailureSourceEnum::GATEWAY,
            PaymentFailureReasonEnum::GATEWAY_ERROR,
            amount: 200.00
        );
        $this->paid($merchant, $lateRetry, $start->copy()->addHours(30));
        $this->paid($merchant, $paidFirstTime, $start);

        $report = new BuildPaymentFailureLossReportAction(
            new PaymentFailureSummaryFilter(
                app: app(Apps::class),
                company: $merchant->getCurrentCompany(),
                from: Carbon::parse('2026-11-01 00:00:00'),
                to: Carbon::parse('2026-11-30 23:59:59'),
            ),
        )->execute();

        $this->assertSame(['total' => 7, 'paid' => 3, 'failed' => 4, 'failure_rate' => 57.14], $report['attempts']);
        $this->assertSame(4, $report['customers']['tried']);
        $this->assertSame(3, $report['customers']['with_failure']);
        $this->assertSame(1, $report['customers']['recovered']);
        $this->assertSame(2, $report['customers']['lost']);
        $this->assertSame(50.0, $report['customers']['lost_share_of_customers_tried']);
        $this->assertSame(700.0, $report['customers']['amount_lost']);

        $byResponsible = collect($report['by_responsible'])->keyBy('responsible');
        $this->assertSame(2, $byResponsible['bank']['failed_attempts']);
        $this->assertSame(50.0, $byResponsible['bank']['share_of_failures']);
        $this->assertSame(28.57, $byResponsible['bank']['share_of_attempts']);
        $this->assertSame(0, $byResponsible['bank']['customers_lost']);
        $this->assertSame(1, $byResponsible['customer']['customers_lost']);
        $this->assertSame(500.0, $byResponsible['customer']['amount_lost']);
        $this->assertSame(1, $byResponsible['gateway']['customers_lost']);
        $this->assertSame(50.0, $byResponsible['gateway']['share_of_lost_customers']);
        $this->assertSame(['gateway_error' => 1], $byResponsible['gateway']['reasons']);
    }

    public function testAFailureWithNoClassifiedLogIsUnclassified(): void
    {
        $merchant = $this->createUser();
        $payment = $this->createPayment(
            companiesId: $merchant->getCurrentCompany()->getId(),
            usersId: $merchant->getId()
        );
        $this->moveTo($payment, Carbon::parse('2026-11-05 08:00:00'));

        $report = new BuildPaymentFailureLossReportAction(
            new PaymentFailureSummaryFilter(
                app: app(Apps::class),
                company: $merchant->getCurrentCompany(),
                from: Carbon::parse('2026-11-01 00:00:00'),
                to: Carbon::parse('2026-11-30 23:59:59'),
            ),
        )->execute();

        $this->assertSame('unclassified', $report['by_responsible'][0]['responsible']);
        $this->assertSame(1, $report['by_responsible'][0]['customers_lost']);
    }

    public function testADayOfGatewayFailuresIsReportedAsAnIncident(): void
    {
        $merchant = $this->createUser();
        $customer = $this->createUser();
        $outage = Carbon::parse('2026-11-24 14:00:00', 'UTC');

        foreach (range(0, 5) as $minute) {
            $this->failed(
                $merchant,
                $customer,
                $outage->copy()->addMinutes($minute),
                PaymentFailureSourceEnum::GATEWAY,
                PaymentFailureReasonEnum::GATEWAY_ERROR
            );
            $this->failed(
                $merchant,
                $customer,
                $outage->copy()->addMinutes($minute),
                PaymentFailureSourceEnum::ISSUER,
                PaymentFailureReasonEnum::INSUFFICIENT_FUNDS
            );
        }
        $this->paid($merchant, $customer, $outage->copy()->subDay());
        $this->paid($merchant, $customer, $outage->copy()->subDays(2));

        $report = new BuildPaymentFailureLossReportAction(
            new PaymentFailureSummaryFilter(
                app: app(Apps::class),
                company: $merchant->getCurrentCompany(),
                from: Carbon::parse('2026-11-01 00:00:00'),
                to: Carbon::parse('2026-11-30 23:59:59'),
            ),
            timezone: 'America/Santo_Domingo',
            incidentMinFailures: 5,
        )->execute();

        $this->assertCount(1, $report['incidents']);
        $incident = $report['incidents'][0];
        $this->assertSame('2026-11-24', $incident['date']);
        $this->assertSame('gateway', $incident['responsible']);
        $this->assertSame(6, $incident['failed_attempts']);
        $this->assertSame(50.0, $incident['share_of_failures']);
        $this->assertSame(50.0, $incident['share_of_day_attempts']);
        $this->assertSame('2026-11-24T10:00:00-04:00', $incident['first_failure_at']);
        $this->assertSame('2026-11-24T10:05:00-04:00', $incident['last_failure_at']);
        $this->assertSame(['gateway_error' => 6], $incident['reasons']);
        $this->assertSame(['attempts' => 8, 'failed' => 6, 'failure_rate' => 75.0], $report['excluding_incidents']);
    }

    public function testRiskHoldsAreNotAnOutage(): void
    {
        $merchant = $this->createUser();
        $customer = $this->createUser();

        foreach (range(0, 5) as $minute) {
            $this->failed(
                $merchant,
                $customer,
                Carbon::parse('2026-11-24 14:00:00')->addMinutes($minute),
                PaymentFailureSourceEnum::RISK_RULES,
                PaymentFailureReasonEnum::HELD_FOR_REVIEW
            );
        }

        $report = new BuildPaymentFailureLossReportAction(
            new PaymentFailureSummaryFilter(
                app: app(Apps::class),
                company: $merchant->getCurrentCompany(),
                from: Carbon::parse('2026-11-01 00:00:00'),
                to: Carbon::parse('2026-11-30 23:59:59'),
            ),
            incidentMinFailures: 5,
        )->execute();

        $this->assertSame([], $report['incidents']);
    }

    public function testFailuresBelowTheThresholdAreNotAnIncident(): void
    {
        $merchant = $this->createUser();
        $customer = $this->createUser();

        foreach (range(0, 3) as $minute) {
            $this->failed(
                $merchant,
                $customer,
                Carbon::parse('2026-11-24 14:00:00')->addMinutes($minute),
                PaymentFailureSourceEnum::GATEWAY,
                PaymentFailureReasonEnum::GATEWAY_ERROR
            );
        }

        $report = new BuildPaymentFailureLossReportAction(
            new PaymentFailureSummaryFilter(
                app: app(Apps::class),
                company: $merchant->getCurrentCompany(),
                from: Carbon::parse('2026-11-01 00:00:00'),
                to: Carbon::parse('2026-11-30 23:59:59'),
            ),
            incidentMinFailures: 5,
        )->execute();

        $this->assertSame([], $report['incidents']);
        $this->assertSame(4, $report['excluding_incidents']['failed']);
    }

    private function failed(
        Users $merchant,
        Users $customer,
        Carbon $at,
        PaymentFailureSourceEnum $source,
        PaymentFailureReasonEnum $reason,
        float $amount = 10.00
    ): Payments {
        $payment = $this->attempt(
            $merchant,
            $customer,
            $at,
            PaymentStatusEnum::FAILED,
            $amount
        );

        PaymentLogs::create([
            'payments_id' => $payment->id,
            'apps_id' => $payment->apps_id,
            'companies_id' => $payment->companies_id,
            'users_id' => $payment->users_id,
            'payment_methods_id' => 0,
            'payable_id' => 0,
            'payable_type' => Order::class,
            'status' => 'payment_error',
            'event_type' => 'payment_error',
            'failure_source' => $source->value,
            'failure_reason' => $reason->value,
            'metadata' => [],
        ]);

        return $payment;
    }

    private function paid(Users $merchant, Users $customer, Carbon $at): Payments
    {
        return $this->attempt(
            $merchant,
            $customer,
            $at,
            PaymentStatusEnum::PAID,
            10.00
        );
    }

    private function attempt(
        Users $merchant,
        Users $customer,
        Carbon $at,
        PaymentStatusEnum $status,
        float $amount
    ): Payments {
        $payment = $this->createPayment(
            status: $status,
            companiesId: $merchant->getCurrentCompany()->getId(),
            usersId: $customer->getId(),
        );
        $payment->amount = $amount;
        $payment->saveQuietly();
        $this->moveTo($payment, $at);

        return $payment;
    }

    private function moveTo(Payments $payment, Carbon $at): void
    {
        Payments::query()->whereKey($payment->id)->toBase()->update(['created_at' => $at]);
    }
}
