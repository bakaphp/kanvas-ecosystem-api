<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SendCustomerPoQuoteTool;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\SalesOrders\Actions\ConfirmSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\ResolveSalesOrderDifferenceAction;
use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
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

    public function testTheCustomersPriceIsWhatTheClientOrderAndTheQuoteCarry(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->receive([[$black->barcode, 'Black', 6, '2.50', '15.00']]);
        $this->assertSame(['line_1_unit_price'], $salesOrder->openDifferenceKeys());
        $this->assertSame(17.40, (float) $salesOrder->order_total, 'Our price until someone decides.');

        $salesOrder = new ResolveSalesOrderDifferenceAction(
            order: $salesOrder,
            key: 'line_1_unit_price',
            resolution: null,
            price: DifferencePriceEnum::CUSTOMER,
        )->execute()->fresh();

        $line = $salesOrder->lines()->sole();
        $this->assertSame(2.50, (float) $line->unit_price);
        $this->assertSame(15.00, (float) $line->line_total);
        $this->assertSame('2.9', $line->match['our_price']);
        $this->assertSame(15.00, (float) $salesOrder->order_total);
        $this->assertSame('Billed at the customer\'s price', $salesOrder->review['differences'][0]['resolution']);

        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();
        $clientOrder = new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();

        $this->assertSame(2.50, (float) $clientOrder->items()->sole()->unit_price_net_amount);
        $this->assertSame(
            [['order_id' => $clientOrder->getId(), 'client_id' => $this->clientCompany->getId()]],
            FakeErpCatalog::$quotes
        );
    }

    public function testAPriceAnsweredAgainTheOtherWayTakesTheLineWithIt(): void
    {
        $black = $this->variant('4511338002490', price: 3.125);
        $salesOrder = $this->receive([[$black->barcode, 'Black', 6, '2.50', '15.00']]);
        $ours = $salesOrder->lines()->sole()->unit_price;
        $this->assertSame('3.125000', $ours);
        $answer = fn (DifferencePriceEnum $price): SalesOrder => new ResolveSalesOrderDifferenceAction(
            order: $salesOrder->fresh(),
            key: 'line_1_unit_price',
            resolution: null,
            price: $price,
        )->execute()->fresh();

        $answer(DifferencePriceEnum::CUSTOMER);
        $twice = $answer(DifferencePriceEnum::CUSTOMER);
        $this->assertSame('3.125', $twice->lines()->sole()->match['our_price'], 'Asked twice, ours is still ours.');
        $this->assertSame(15.00, (float) $twice->order_total);

        $back = $answer(DifferencePriceEnum::OURS);
        $line = $back->lines()->sole();
        $this->assertSame($ours, $line->unit_price);
        $this->assertSame(18.75, (float) $back->order_total);
        $this->assertArrayNotHasKey('price_billed', $line->match);
        $this->assertArrayNotHasKey('our_price', $line->match);
        $this->assertSame('Billed at our price', $back->review['differences'][0]['resolution']);
    }

    public function testAPoPrintedAtZeroIsNeverBilledAtTheCustomersPrice(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->receive([[$black->barcode, 'Black', 6, '0.00', '0.00']]);
        $open = $salesOrder->openDifferenceKeys();
        $this->assertContains('line_1_unit_price', $open);

        try {
            new ResolveSalesOrderDifferenceAction(
                order: $salesOrder,
                key: 'line_1_unit_price',
                resolution: null,
                price: DifferencePriceEnum::CUSTOMER,
            )->execute();
            $this->fail('A price of 0 must not be billed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('shows no price (0)', $e->getMessage());
        }

        $salesOrder = $salesOrder->fresh();
        $this->assertSame(17.40, (float) $salesOrder->order_total);
        $this->assertSame($open, $salesOrder->openDifferenceKeys(), 'Nothing is recorded either.');
    }

    public function testAPriceAnswerIsRefusedOnceThePoIsConfirmed(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->receive([[$black->barcode, 'Black', 6, '2.50', '15.00']]);
        new ResolveSalesOrderDifferenceAction($salesOrder, 'line_1_unit_price', 'Billed at our price')->execute();
        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder->fresh(), feasibilityConfirmed: true)->execute();

        $this->expectExceptionMessage('Only a customer PO still being reviewed can be changed this way.');

        new ResolveSalesOrderDifferenceAction(
            order: $salesOrder->fresh(),
            key: 'line_1_unit_price',
            resolution: null,
            price: DifferencePriceEnum::CUSTOMER,
        )->execute();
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

    public function testARefusalNeverReplacesAQuoteAnotherRunSentMeanwhile(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        FakeErpCatalog::$onPush = function () use ($salesOrder): void {
            FakeErpCatalog::$onPush = null;
            new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();
            FakeErpCatalog::$refuseQuote = 'This record already exists';
        };

        try {
            new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();
            $this->fail('A refused quote was taken as sent.');
        } catch (ValidationException) {
        }

        $quote = $salesOrder->fresh()->erpQuote();
        $this->assertSame('sent', $quote['status']);
        $this->assertSame('EST-' . $salesOrder->order_id, $quote['number']);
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

    public function testAnOrderOfTheCompanyWithUnreadableMetadataDoesNotStopTheNextOne(): void
    {
        $black = $this->variant('4511338002490');
        $first = new CreateClientOrderFromSalesOrderAction(
            $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']])
        )->execute();
        DB::connection('commerce')
            ->table('orders')
            ->where('id', $first->getId())
            ->update(['metadata' => '']);

        $salesOrder = $this->confirmed(
            [[$black->barcode, 'Black', 12, '2.90', '34.80']],
            poNumber: 'PO-SECOND'
        );
        $second = new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();

        $this->assertNotSame($first->getId(), $second->getId());
        $this->assertSame('sent', $salesOrder->fresh()->erpQuote()['status']);
    }

    public function testAnOrderThatCannotBeMadeStopsShowingAQuoteOnItsWay(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        $line = $salesOrder->lines()->firstOrFail();
        $line->inventory_variant_id = null;
        $line->sku = 'NOT-IN-THE-CATALOG';
        $line->saveOrFail();

        try {
            new CreateClientOrderFromSalesOrderAction($salesOrder)->execute();
            $this->fail('An order was made for a line that names no product.');
        } catch (ValidationException) {
        }

        $quote = $salesOrder->fresh()->erpQuote();
        $this->assertSame('failed', $quote['status']);
        $this->assertStringContainsString('is not a product of the catalog', $quote['error']);
        $this->assertNull($salesOrder->fresh()->order_id);
        $this->assertSame([], FakeErpCatalog::$quotes);
    }

    public function testALineAskingForZeroWaitsForAPersonAndTheRestIsOrdered(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');

        $salesOrder = $this->receive([
            [$black->barcode, 'Black', 6, '2.90', '17.40'],
            [$blender->barcode, 'Blender', 0, '2.90', '0.00'],
        ]);

        $this->assertSame(6.0, (float) $salesOrder->lines()->sole()->quantity);
        $this->assertContains('line_2_unreadable', $salesOrder->openDifferenceKeys());
    }

    public function testAFailureOnOurSideIsRecordedInPlainWords(): void
    {
        $black = $this->variant('4511338002490');
        $salesOrder = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        Notification::fake();

        new CreateClientOrderFromSalesOrderJob($this->kanvasApp, $salesOrder)
            ->failed(new Exception('SQLSTATE[HY000]: General error'));

        $quote = $salesOrder->fresh()->erpQuote();
        $this->assertSame('failed', $quote['status']);
        $this->assertSame(CreateClientOrderFromSalesOrderAction::FAILED_ON_OUR_SIDE, $quote['error']);
        Notification::assertSentTo(
            $this->user,
            CustomerPoIntakeNotification::class,
            static fn (CustomerPoIntakeNotification $mail): bool => ! str_contains(
                $mail->getData()['message'],
                'SQLSTATE'
            )
        );
    }

    public function testAFailedRunNeverMarksAQuoteAlreadySentOrAnOrderExpectingNone(): void
    {
        $black = $this->variant('4511338002490');
        $sent = $this->confirmed([[$black->barcode, 'Black', 6, '2.90', '17.40']]);
        new CreateClientOrderFromSalesOrderAction($sent)->execute();
        $received = $this->receive(
            [[$black->barcode, 'Black', 12, '2.90', '34.80']],
            poNumber: 'PO-NOT-CONFIRMED'
        );

        new CreateClientOrderFromSalesOrderAction($sent->fresh())->recordFailure(new Exception('Timed out'));
        new CreateClientOrderFromSalesOrderAction($received)->recordFailure(new Exception('Timed out'));

        $this->assertSame('sent', $sent->fresh()->erpQuote()['status']);
        $this->assertNull($received->fresh()->erpQuote());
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
    private function confirmed(array $rows, ?string $poNumber = null): SalesOrder
    {
        $salesOrder = $this->receive($rows, $poNumber);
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
