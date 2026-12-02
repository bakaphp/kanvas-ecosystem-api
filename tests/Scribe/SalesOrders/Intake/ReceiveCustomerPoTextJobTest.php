<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\Jobs\ReceiveCustomerPoTextJob;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoIntakeNotification;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\TestCase;

/**
 * A PO typed in an email to the PO inbox, with nothing attached, becomes a sales order like any other, the
 * mailbox's owner is told, and the same email delivered twice is one PO. Serial: the ERP choice is an app setting.
 */
#[Group('serial')]
class ReceiveCustomerPoTextJobTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'commerce', 'crm', 'accounting'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustomerPoTenant();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        $this->tearDownCustomerPoTenant();
        parent::tearDown();
    }

    public function testTheEmailBodyBecomesASalesOrderOnceAndTheOwnerIsTold(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoDocumentAgent::fake([[
            'po_number' => '3848',
            'lines' => [['upc' => $black->barcode, 'quantity' => 3, 'unit_price' => 2.90]],
        ]]);
        $messageId = '<po-text-' . uniqid() . '@mailgun.example.test>';

        $this->job($messageId)->handle();
        $this->job($messageId)->handle();

        $orders = SalesOrder::query()
            ->where('companies_id', $this->seller->getId())
            ->where('customer_po_number', '3848')
            ->get();
        $this->assertCount(1, $orders, 'A redelivered email is not a second PO.');
        $this->assertSame($this->customer->getId(), (int) $orders->first()->customer_organization_id);
        $this->assertStringContainsString('three black markers', (string) $orders->first()->notes);
        Notification::assertSentToTimes($this->user, CustomerPoIntakeNotification::class, 1);
    }

    private function job(string $messageId): ReceiveCustomerPoTextJob
    {
        return new ReceiveCustomerPoTextJob(
            $this->kanvasApp,
            $this->seller,
            'PO 3848: three black markers please',
            $messageId,
            'Buyer <' . $this->clientCompany->email . '>',
            $this->user,
            $this->user,
        );
    }
}
