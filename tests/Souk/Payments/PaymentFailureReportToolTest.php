<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Neuron\Tools\Souk\PaymentFailureReportTool;
use Kanvas\Souk\Payments\Models\Payments;
use Tests\Souk\Payments\Support\CreatesPayments;
use Tests\TestCase;

final class PaymentFailureReportToolTest extends TestCase
{
    use CreatesPayments;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    public function testReportsTheAgentCompanyFailures(): void
    {
        $merchant = $this->createUser();
        $company = $merchant->getCurrentCompany();
        $payment = $this->createPayment(companiesId: $company->getId(), usersId: $merchant->getId());
        Payments::query()->whereKey($payment->id)->toBase()->update(['created_at' => Carbon::now()->subDays(2)]);

        $report = new PaymentFailureReportTool()
            ->withContext(app(Apps::class), $company, $merchant)
            ->__invoke(timezone: 'UTC');

        $this->assertSame(1, $report['attempts']['failed']);
        $this->assertSame(1, $report['customers']['lost']);
        $this->assertSame('unclassified', $report['by_responsible'][0]['responsible']);
    }

    public function testNeverReadsAnotherCompanysPayments(): void
    {
        $merchant = $this->createUser();
        $other = $this->createUser();
        $own = $this->createPayment(companiesId: $merchant->getCurrentCompany()->getId(), usersId: $merchant->getId());
        $foreign = $this->createPayment(companiesId: $other->getCurrentCompany()->getId(), usersId: $other->getId());
        Payments::query()
            ->whereKey([$own->id, $foreign->id])
            ->toBase()
            ->update(['created_at' => Carbon::now()->subDays(2)]);

        $report = new PaymentFailureReportTool()
            ->withContext(app(Apps::class), $merchant->getCurrentCompany(), $merchant)
            ->__invoke(timezone: 'UTC');

        $this->assertSame(1, $report['attempts']['total']);
        $this->assertSame(1, $report['customers']['tried']);
    }

    public function testRefusesAnUnknownOrderType(): void
    {
        $merchant = $this->createUser();

        $report = new PaymentFailureReportTool()
            ->withContext(app(Apps::class), $merchant->getCurrentCompany(), $merchant)
            ->__invoke(order_type: 'groceries');

        $this->assertSame('error', $report['status']);
    }
}
