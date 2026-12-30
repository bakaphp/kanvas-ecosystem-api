<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Scribe\SalesOrders\Actions\CancelSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\ResolveSalesOrderDifferencesAction;
use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoColumnMapAgent;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Services\SalesOrderValidityService;
use Kanvas\Souk\Orders\Models\Order;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\Scribe\SalesOrders\Intake\Concerns\CreatesCustomerPeople;
use Tests\Scribe\SalesOrders\Intake\Fakes\FakeErpCatalog;
use Tests\TestCase;

/**
 * A customer's PO becomes the seller's sales order for it: matched to the catalog, priced for the client, and
 * reviewed, so every line Kanvas could not settle on its own is an open difference Scribe's confirmation waits
 * on. Serial: the ERP choice and the client-price switch are app settings.
 */
#[Group('serial')]
class ReceiveCustomerPoActionTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use CreatesCustomerPeople;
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

    public function testThePoIsASalesOrderOnTheSellerPricedForTheClient(): void
    {
        $black = $this->variant('4511338002490', stock: 100, price: 3.50);
        $blender = $this->variant('4511338002483', stock: 100, price: 3.50);
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 2.90]);

        $result = $this->submit($this->csv([
            [$black->barcode, 'Black', 6, '2.90', '17.40'],
            [$blender->barcode, 'Blender', 3, '3.14', '9.42'],
            ['4511338099995', 'Not in Kanvas', 1, '5.00', '5.00'],
        ]), poNumber: '3848');

        $this->assertSame(CustomerPoIntakeResult::CREATED, $result->outcome, implode(' ', $result->problems));
        $salesOrder = $result->salesOrder;
        $this->assertSame($this->seller->getId(), (int) $salesOrder->companies_id);
        $this->assertSame($this->customer->getId(), (int) $salesOrder->customer_organization_id);
        $this->assertSame(PoSourceEnum::CUSTOMER_PO, $salesOrder->po_source);
        $this->assertSame(SalesOrderStatusEnum::RECEIVED, $salesOrder->document_status);
        $this->assertSame('3848', $salesOrder->customer_po_number);
        $this->assertCount(3, $salesOrder->lines, 'An unmatched line is still a line, held open by the review.');

        $blenderLine = $salesOrder->lines->firstWhere('inventory_variant_id', $blender->getId());
        $this->assertSame(2.90, (float) $blenderLine->unit_price, 'The client\'s price, not the one on the PO.');
        $this->assertSame('client_channel', $blenderLine->match['price_source']);

        $unmatched = $salesOrder->lines->firstWhere('inventory_variant_id', null);
        $this->assertSame(5.0, (float) $unmatched->unit_price, 'An unmatched line shows the price the customer wrote.');

        $this->assertSame(CustomerPoReviewService::SOURCE, $salesOrder->review['source']);
        $this->assertNotNull($salesOrder->reviewed_at);
        $this->assertEqualsCanonicalizing(['line_2_unit_price', 'line_3_product'], $salesOrder->openDifferenceKeys());
        $stored = $salesOrder->fresh();
        $this->assertNotNull($stored->intake_source, 'A list can tell it came through the intake.');
        $this->assertSame(2, $stored->open_differences_count);
        $this->assertSame(0, Order::query()->where('companies_id', $this->clientCompany->getId())->count(), 'Nothing reaches the client before confirmation.');
        $this->assertSame(0, FakeErpCatalog::$refreshes, 'Prices synced today must not be refreshed.');
    }

    public function testALineWithNoPriceInTheCatalogIsAnOpenDifferenceEvenWhenThePoStatesNoPrice(): void
    {
        $free = $this->variant('4511338002490', price: 0.0);

        $salesOrder = $this->submit($this->csv([
            [$free->barcode, 'Free item', 2, '', ''],
        ]))->salesOrder;

        $this->assertContains('line_1_no_price', $salesOrder->openDifferenceKeys());
        $this->assertContains('price_missing', $salesOrder->lines->first()->match['flags']);
    }

    public function testAnAnswerToEveryPriceNeverBillsALineWithNoCatalogPriceAtZero(): void
    {
        $free = $this->variant('4511338002490', price: 0.0);
        $priced = $this->variant('4511338002483', price: 3.50);

        $salesOrder = $this->submit($this->csv([
            [$free->barcode, 'Free item', 2, '3.14', '6.28'],
            [$priced->barcode, 'Priced item', 3, '3.14', '9.42'],
        ]))->salesOrder;

        $this->assertEqualsCanonicalizing(
            ['line_1_unit_price', 'line_1_no_price', 'line_2_unit_price'],
            $salesOrder->openDifferenceKeys()
        );

        $order = new ResolveSalesOrderDifferencesAction(
            $salesOrder,
            [],
            null,
            price: DifferencePriceEnum::OURS
        )->execute();

        $this->assertSame(['line_1_no_price'], $order->openDifferenceKeys());

        $this->expectException(ValidationException::class);

        new ResolveSalesOrderDifferencesAction(
            $order,
            ['line_1_no_price'],
            null,
            price: DifferencePriceEnum::OURS
        )->execute();
    }

    public function testAPoWithNoNumberOrDateTakesOurs(): void
    {
        $black = $this->variant('4511338002490');

        $salesOrder = $this->submit($this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]))->salesOrder;

        $this->assertSame($salesOrder->order_number, $salesOrder->customer_po_number);
        $this->assertSame(Carbon::now()->toDateString(), $salesOrder->customer_po_date->toDateString());
        $this->assertTrue($salesOrder->carriesOurPoNumber());
    }

    public function testThePoSentByTheClientItselfIsSigned(): void
    {
        $black = $this->variant('4511338002490');

        $fromClient = $this->submit($this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]), sender: $this->clientCompany->email)->salesOrder;
        $forwarded = $this->submit($this->csv([[$black->barcode, 'Black', 4, '2.90', '11.60']]), sender: 'rep@elsewhere.test')->salesOrder;

        $this->assertTrue($fromClient->signature_checklist[SalesOrderValidityService::AUTHORIZED_SIGNER]);
        $this->assertFalse($forwarded->signature_checklist[SalesOrderValidityService::AUTHORIZED_SIGNER]);
    }

    public function testTheSameFileTwiceIsTheSameSalesOrder(): void
    {
        $black = $this->variant('4511338002490');
        $file = $this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]);

        $first = $this->submit($file);
        $second = $this->submit($file);

        $this->assertSame(CustomerPoIntakeResult::DUPLICATE, $second->outcome);
        $this->assertSame($first->salesOrder->getId(), $second->salesOrder->getId());
    }

    /**
     * A PO with no number of its own is told apart by its file alone. Once its first order is cancelled, two
     * orders carry that file: the one that still stands is the one a third send answers with.
     */
    public function testAfterACancelTheSameFileIsOneNewOrderHoweverOftenItIsSent(): void
    {
        $black = $this->variant('4511338002490');
        $file = $this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]);

        $rejected = $this->submit($file)->salesOrder;
        new CancelSalesOrderAction($rejected, 'Came in wrong')->execute();
        $received = $this->submit($file);
        $again = $this->submit($file);

        $this->assertSame(CustomerPoIntakeResult::CREATED, $received->outcome, implode(' ', $received->problems));
        $this->assertNotSame($rejected->getId(), $received->salesOrder->getId());
        $this->assertSame(CustomerPoIntakeResult::DUPLICATE, $again->outcome);
        $this->assertSame($received->salesOrder->getId(), $again->salesOrder->getId());
    }

    public function testStalePricesAreRefreshedAndAnItemTheErpHasIsImported(): void
    {
        FakeErpCatalog::$syncedAt = Carbon::now()->subDays(3);
        FakeErpCatalog::$items = ['4511338009062' => 'CMSK25IP68'];
        FakeErpCatalog::$onImport = function (): bool {
            $this->variant('4511338009062');

            return true;
        };

        $salesOrder = $this->submit($this->csv([['4511338009062', 'Orange', 3, '2.90', '8.70']]))->salesOrder;

        $this->assertSame(['CMSK25IP68'], FakeErpCatalog::$imported);
        $this->assertGreaterThanOrEqual(1, FakeErpCatalog::$refreshes);
        $this->assertSame([], $salesOrder->openDifferenceKeys());
    }

    public function testTwoLinesOfTheSameProductShareItsStock(): void
    {
        $black = $this->variant('4511338002490', stock: 10);

        $salesOrder = $this->submit($this->csv([
            [$black->barcode, 'Black', 6, '2.90', '17.40'],
            [$black->barcode, 'Black again', 6, '2.90', '17.40'],
        ]))->salesOrder;

        $matches = $salesOrder->lines->sortBy('line_number')->pluck('match')->values();
        $this->assertSame([6.0, 4.0], [(float) $matches[0]['allocated_quantity'], (float) $matches[1]['allocated_quantity']]);
        $this->assertContains('short', $matches[1]['flags']);
        $this->assertSame(['line_2_stock'], $salesOrder->openDifferenceKeys());
        $this->assertContains('repeated_item', $matches[0]['flags']);
        $this->assertContains('repeated_item', $matches[1]['flags']);
    }

    public function testALineWhoseTotalIsQuantityTimesPriceIsNotAskedAboutItsPackSize(): void
    {
        $nibs = $this->variant('4511338010082', price: 2.16, stock: 100);
        $portrait = $this->variant('4511338062951', price: 11.96);

        $salesOrder = $this->submit($this->csv([
            [$nibs->barcode, 'Medium Broad Nibs', 60, '2.16', '129.60000000000002'],
            [$portrait->barcode, 'Ciao Portrait 6pk', 5, '11.96', '59.800000000000004'],
        ]))->salesOrder;

        $this->assertSame([], $salesOrder->openDifferenceKeys());
        $this->assertSame([60.0, 5.0], $salesOrder->lines->sortBy('line_number')->pluck('quantity')->map(fn ($q) => (float) $q)->values()->all());
    }

    public function testAnUnknownClientMakesNothingAndSaysWhy(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoColumnMapAgent::fake([['mapping' => self::MAP, 'skip_row_patterns' => [], 'buyer_name' => 'Nobody Known']]);
        $before = SalesOrder::query()->where('companies_id', $this->seller->getId())->count();

        $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'email',
            fileBytes: $this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]),
            senderEmail: 'stranger@nobody.test',
        ))->execute();

        $this->assertSame(CustomerPoIntakeResult::NEEDS_ATTENTION, $result->outcome);
        $this->assertStringContainsString('Nobody Known', $result->problems[0]);
        $this->assertStringContainsString("sender's email stranger@nobody.test", $result->problems[0]);
        $this->assertStringNotContainsString('Similar customers', $result->problems[0]);
        $this->assertSame($before, SalesOrder::query()->where('companies_id', $this->seller->getId())->count());
    }

    public function testAnUnknownClientNamedLikeACustomerSuggestsThatCustomerButNeverPicksIt(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoColumnMapAgent::fake([[
            'mapping' => self::MAP,
            'skip_row_patterns' => [],
            'buyer_name' => $this->customer->name . ' Monroe',
        ]]);

        $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'email',
            fileBytes: $this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]),
        ))->execute();

        $this->assertSame(CustomerPoIntakeResult::NEEDS_ATTENTION, $result->outcome);
        $this->assertNull($result->salesOrder);
        $this->assertStringContainsString('Similar customers: ' . $this->customer->name . '.', $result->problems[0]);
        $this->assertStringContainsString('Which client is it?', $result->problems[0]);
    }

    public function testAClientIsFoundByTheBuyerNameOnThePo(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoColumnMapAgent::fake([['mapping' => self::MAP, 'skip_row_patterns' => [], 'buyer_name' => $this->customer->name]]);

        $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'email',
            fileBytes: $this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]),
        ))->execute();

        $this->assertSame($this->customer->getId(), (int) $result->salesOrder?->customer_organization_id);
    }

    public function testACustomerIsFoundByThePersonWhoseEmailIsOnThePo(): void
    {
        $walkIn = $this->customerOrganization($this->seller, 'Corner Art Shop');
        $buyerEmail = $this->buyerEmail();
        $this->personOf($walkIn, $this->seller, $buyerEmail);
        $black = $this->variant('4511338002490');
        CustomerPoColumnMapAgent::fake([[
            'mapping' => self::MAP,
            'skip_row_patterns' => [],
            'buyer_name' => 'The ' . $walkIn->name,
            'buyer_email' => $buyerEmail,
        ]]);

        $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'email',
            fileBytes: $this->csv([[$black->barcode, 'Black', 3, '2.90', '8.70']]),
            senderEmail: 'rep-' . uniqid() . '@elsewhere.test',
        ))->execute();

        $this->assertSame(
            $walkIn->getId(),
            (int) $result->salesOrder?->customer_organization_id,
            implode(' ', $result->problems)
        );
    }

    public function testAWholeTableReadingTheFileConfirmsIsAnOrderWithNothingToCompare(): void
    {
        $this->assertSame([], $this->submitWholeTable(total: 8.70)->openDifferenceKeys());
    }

    public function testAWholeTableReadingTheFileDoesNotConfirmIsAnOrderAPersonHasToCompare(): void
    {
        $salesOrder = $this->submitWholeTable(total: 99.0);

        $this->assertSame([CustomerPoReviewService::FILE_READING_KEY], $salesOrder->openDifferenceKeys());
        $this->assertStringContainsString("the PO's total is 99", $salesOrder->differences()[0]['quote_value']);

        try {
            new ResolveSalesOrderDifferencesAction($salesOrder, [], 'fine by us')->execute();
            $this->fail('A blanket answer took the file reading check.');
        } catch (ValidationException) {
            $this->assertNotSame([], $salesOrder->refresh()->openDifferenceKeys());
        }

        new ResolveSalesOrderDifferencesAction(
            $salesOrder->refresh(),
            [CustomerPoReviewService::FILE_READING_KEY],
            'compared with the file'
        )->execute();

        $this->assertSame([], $salesOrder->refresh()->openDifferenceKeys());
    }

    private function submitWholeTable(float $total): SalesOrder
    {
        $black = $this->variant('4511338002490', stock: 100);
        $this->clientPrices([$black->barcode => 2.90]);
        CustomerPoColumnMapAgent::fake([['mapping' => [], 'skip_row_patterns' => []]]);
        StructuredRead::fake([[
            'lines' => [['upc' => $black->barcode, 'quantity' => 3, 'unit_price' => 2.90, 'line_total' => 8.70]],
            'po_total' => $total,
        ]]);

        $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'console',
            fileBytes: "a,b,c,d\n{$black->barcode},3,2.90,8.70\n",
            client: $this->customer,
        ))->execute();

        $this->assertNotNull($result->salesOrder, implode(' ', $result->problems));

        return $result->salesOrder;
    }

    private function submit(string $csv, ?string $poNumber = null, ?string $sender = null): CustomerPoIntakeResult
    {
        CustomerPoColumnMapAgent::fake([['mapping' => self::MAP, 'skip_row_patterns' => [], 'po_number' => $poNumber]]);

        return new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'console',
            fileBytes: $csv,
            client: $this->customer,
            senderEmail: $sender,
        ))->execute();
    }
}
