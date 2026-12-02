<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SendCustomerPoQuoteTool;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\SalesOrders\Actions\ConfirmSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\CreateClientOrderFromSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoColumnMapAgent;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Jobs\CreateClientOrderFromSalesOrderJob;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoIntakeNotification;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Souk\Orders\Models\Order;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\Scribe\SalesOrders\Intake\Fakes\FakeErpCatalog;
use Tests\TestCase;

/**
 * Scribe's confirmation is the approval: once a customer PO's sales order is confirmed, the client gets the order
 * it would have placed on the portal and the ERP gets the quote, once. Serial: the ERP choice is an app setting.
 */
#[Group('serial')]
class ConfirmCustomerPoTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'commerce', 'crm', 'accounting'];

    private const array MAP = ['upc' => 'UPC', 'description' => 'Name', 'quantity' => 'Qty', 'unit_price' => 'Price', 'line_total' => 'Total'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustomerPoTenant();
    }

    protected function tearDown(): void
    {
        $this->tearDownCustomerPoTenant();
        parent::tearDown();
    }

    public function testConfirmingGivesTheClientItsOwnOrderAndQuotesIt(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->receive([[$black->barcode, 'Black', 6, '2.90', '17.40']], poNumber: '3848');
        Queue::fake();

        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();
        Queue::assertPushed(CreateClientOrderFromSalesOrderJob::class);

        $clientOrder = new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();

        $this->assertSame($this->clientCompany->getId(), (int) $clientOrder->companies_id);
        $this->assertSame($this->user->getId(), (int) $clientOrder->users_id, 'The client owner orders when the sender is not one of its users.');
        $this->assertNull($clientOrder->parent_id);
        $this->assertSame('3848', $clientOrder->metadata['poNumber']);
        $this->assertSame($salesOrder->getId(), $clientOrder->metadata['customer_po']['sales_order_id']);

        $item = $clientOrder->items()->firstOrFail();
        $this->assertSame(6.0, (float) $item->quantity);
        $this->assertSame($this->warehouse->getId(), (int) $item->metadata['warehouses_id']);
        $this->assertArrayNotHasKey('flags', $item->metadata['customer_po_line'], 'The review stays on the sales order.');

        $this->assertSame([['order_id' => $clientOrder->getId(), 'client_id' => $this->clientCompany->getId()]], FakeErpCatalog::$quotes);
        $salesOrder = $salesOrder->fresh();
        $this->assertSame($clientOrder->getId(), (int) $salesOrder->order_id);
        $this->assertSame('EST-' . $clientOrder->getId(), $salesOrder->get(CreateClientOrderFromSalesOrderAction::QUOTE_FIELD)['number']);
    }

    public function testWithNoErpAConfirmedPoGetsOneDraftInvoiceAtTheConfirmedPrices(): void
    {
        $this->kanvasApp->del(CustomerPoConfigurationEnum::ERP->value);
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);

        $order = new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();

        $invoice = Invoice::query()->where('order_id', $order->getId())->sole();
        $this->assertSame(InvoiceDocumentStatusEnum::DRAFT, $invoice->document_status);
        $this->assertSame($this->seller->getId(), (int) $invoice->companies_id);
        $this->assertSame($this->customer->getId(), (int) $invoice->customer_organization_id);
        $this->assertEqualsWithDelta(17.40, (float) $invoice->total_native, 0.001);
        $this->assertNull($salesOrder->fresh()->erpQuote(), 'No ERP, so no quote to wait for.');
    }

    public function testAnOrderConfirmedBeforeTheErpWasRemovedStopsWaitingForAQuote(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        $this->assertSame('pending', $salesOrder->erpQuote()['status']);
        $this->kanvasApp->del(CustomerPoConfigurationEnum::ERP->value);

        new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();

        $this->assertNull($salesOrder->fresh()->erpQuote());
    }

    public function testAnOpenLineStopsConfirmation(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->receive([
            [$black->barcode, 'Black', 6, '2.90', '17.40'],
            ['4511338099995', 'Not in Kanvas', 1, '5.00', '5.00'],
        ]);

        try {
            new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();
            $this->fail('A sales order with an unmatched line was confirmed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('line_2_product', $e->getMessage());
        }

        $this->assertSame(0, Order::query()->where('companies_id', $this->clientCompany->getId())->count());
    }

    public function testARefusedQuoteIsRecordedAndSendingAgainReusesTheOrder(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        FakeErpCatalog::$refuseQuote = 'Customer is on credit hold';

        try {
            new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();
            $this->fail('A refused quote was taken as sent.');
        } catch (ValidationException) {
        }

        $this->assertSame('Customer is on credit hold', $salesOrder->fresh()->get(CreateClientOrderFromSalesOrderAction::QUOTE_FIELD)['error']);
        $this->assertSame(1, Order::query()->where('companies_id', $this->clientCompany->getId())->count());

        FakeErpCatalog::$refuseQuote = null;
        $sent = new SendCustomerPoQuoteTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->__invoke(order_number: $salesOrder->order_number);

        $this->assertTrue($sent['sent'], json_encode($sent));
        $this->assertSame(1, Order::query()->where('companies_id', $this->clientCompany->getId())->count());
        $this->assertCount(1, FakeErpCatalog::$quotes);
    }

    public function testAnOrderMadeBeforeItsLinkWasSavedIsNotMadeTwice(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        $first = new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();
        $this->assertNull($first->metadata['poNumber'], 'Our own number is never passed on as the customer\'s PO number.');

        $salesOrder = $salesOrder->fresh();
        $salesOrder->order_id = null;
        $salesOrder->saveOrFail();
        $second = new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();

        $this->assertSame($first->getId(), $second->getId());
    }

    public function testTheOwnerIsToldWhenTheQuoteKeepsFailing(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        Notification::fake();

        new CreateClientOrderFromSalesOrderJob($this->kanvasApp, $salesOrder)->failed(new Exception('Customer is on credit hold'));

        Notification::assertSentTo($this->user, CustomerPoIntakeNotification::class);
    }

    public function testACustomerWithNoPortalCompanyIsPricedFromTheCatalogAndItsOrderStaysWithTheSeller(): void
    {
        /** @var Organization $walkIn */
        $walkIn = Organization::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->seller->getId(),
            'users_id' => $this->user->getId(),
            'name' => 'Walk In ' . uniqid(),
            'email' => 'buyer-' . uniqid() . '@walkin.test',
        ]);
        $black = $this->variant('4511338002490', price: 3.25);
        $this->clientPrices([$black->barcode => 2.90]);
        CustomerPoColumnMapAgent::fake([['mapping' => self::MAP, 'skip_row_patterns' => [], 'po_number' => null]]);

        $salesOrder = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'console',
            fileBytes: $this->csv([[$black->barcode, 'Black', 6, '3.25', '19.50']]),
            senderEmail: $walkIn->email,
        ))->execute()->salesOrder;

        $this->assertNotNull($salesOrder, 'A customer with no company is not turned away.');
        $this->assertSame($walkIn->getId(), (int) $salesOrder->customer_organization_id);
        $line = $salesOrder->lines()->firstOrFail();
        $this->assertSame(3.25, (float) $line->unit_price, 'The catalog price, not another client\'s.');
        $this->assertSame('default', $line->match['price_source']);
        $this->assertSame([], $salesOrder->openDifferenceKeys());

        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();
        $order = new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();

        $this->assertSame($this->seller->getId(), (int) $order->companies_id);
        $this->assertSame([['order_id' => $order->getId(), 'client_id' => null]], FakeErpCatalog::$quotes);
    }

    /**
     * @param list<array{0: string, 1: string, 2: int, 3: string, 4: string}> $rows
     */
    private function confirmed(array $rows): SalesOrder
    {
        $salesOrder = $this->receive($rows);
        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();

        return $salesOrder->fresh();
    }

    /**
     * Sent by the client itself, so the authorized signer is ticked and confirmation turns only on the lines.
     *
     * @param list<array{0: string, 1: string, 2: int, 3: string, 4: string}> $rows
     */
    private function receive(array $rows, ?string $poNumber = null): SalesOrder
    {
        CustomerPoColumnMapAgent::fake([['mapping' => self::MAP, 'skip_row_patterns' => [], 'po_number' => $poNumber]]);

        return new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'console',
            fileBytes: $this->csv($rows),
            client: $this->customer,
            senderEmail: $this->clientCompany->email,
        ))->execute()->salesOrder;
    }
}
