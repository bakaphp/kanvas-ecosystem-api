<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ConvertQuoteToSalesOrderTool;
use Kanvas\Inventory\Products\Factories\ProductFactory;
use Kanvas\Inventory\Variants\Factories\VariantFactory;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Quotes\Actions\AcceptQuoteAction;
use Kanvas\Scribe\Quotes\Actions\ConvertQuoteToSalesOrderAction;
use Kanvas\Scribe\Quotes\Actions\CreateQuoteAction;
use Kanvas\Scribe\Quotes\Actions\SendQuoteAction;
use Kanvas\Scribe\Quotes\DataTransferObject\Quote as QuoteData;
use Kanvas\Scribe\Quotes\DataTransferObject\QuoteLine as QuoteLineData;
use Kanvas\Scribe\Quotes\Enums\QuoteStatusEnum;
use Kanvas\Scribe\Quotes\Exceptions\InvalidQuoteTransitionException;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\SalesOrders\Actions\ConfirmSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\CreateClientOrderFromSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Jobs\CreateClientOrderFromSalesOrderJob;
use PHPUnit\Framework\Attributes\Group;
use Spatie\LaravelData\DataCollection;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\Scribe\SalesOrders\Intake\Fakes\FakeErpCatalog;
use Tests\TestCase;

/**
 * A quote the customer accepted joins the flow a customer PO follows: it becomes a sales order, a person
 * confirms it, and the order is made. Serial: the ERP choice is an app setting.
 */
#[Group('serial')]
class QuoteToSalesOrderTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = [
        'mysql',
        'ecosystem',
        'inventory',
        'commerce',
        'crm',
        'social',
        'accounting',
    ];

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

    public function testAnAcceptedGoodsQuoteBecomesASalesOrderAndOnConfirmationTheOrder(): void
    {
        $black = $this->variant('4511338002490');
        $quote = $this->acceptedQuote($this->customer, [$this->product($black, 6, 2.90), $this->training()]);

        $salesOrder = new ConvertQuoteToSalesOrderAction($quote, $this->user)->execute();

        $this->assertSame(PoSourceEnum::ACCEPTED_QUOTE, $salesOrder->po_source);
        $this->assertSame($quote->getId(), (int) $salesOrder->quote_id);
        $this->assertEqualsWithDelta(6 * 2.90 + 50, (float) $salesOrder->order_total, 0.001);
        $this->assertSame([], $salesOrder->openDifferenceKeys());
        $this->assertNotNull($salesOrder->reviewed_at, 'Our own quote needs no review against itself.');
        $this->assertSame(
            [$black->getId(), null],
            $salesOrder->lines->pluck('inventory_variant_id')->all(),
            'The service line rides along with no product.'
        );
        $this->assertSame(QuoteStatusEnum::CONVERTED, $quote->fresh()->status);
        $this->assertSame(
            $salesOrder->getId(),
            new ConvertQuoteToSalesOrderAction($quote->fresh(), $this->user)->execute()->getId(),
            'Asked twice, it is the same sales order.'
        );

        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();
        Queue::assertPushed(CreateClientOrderFromSalesOrderJob::class);
        $order = new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();

        $this->assertSame($this->clientCompany->getId(), (int) $order->companies_id, 'A portal client sees it.');
        $this->assertSame(1, $order->items()->count(), 'Only the goods are ordered.');
        $this->assertNull($order->metadata['poNumber'], 'Our quote number is not the customer\'s PO number.');
        $this->assertCount(1, FakeErpCatalog::$quotes);
        $this->assertSame(
            0,
            Invoice::query()->where('order_id', $order->getId())->count(),
            'A seller with an ERP is invoiced there.'
        );
    }

    public function testACustomerWithNoPortalCompanyGetsTheOrderInTheSellersCompanyUnderTheirOwnName(): void
    {
        [$walkIn, $contact] = $this->walkInCustomer();
        $black = $this->variant('4511338002490');
        $quote = $this->acceptedQuote($walkIn, [$this->product($black, 2, 2.90)], $contact);

        $salesOrder = new ConvertQuoteToSalesOrderAction($quote, $this->user)->execute();
        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();
        $order = new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();

        $this->assertSame($this->seller->getId(), (int) $order->companies_id);
        $this->assertSame($contact->getId(), (int) $order->people_id);
    }

    public function testWithNoErpTheOrderGetsOneDraftInvoiceBilledAsItWasQuoted(): void
    {
        $this->kanvasApp->del(CustomerPoConfigurationEnum::ERP->value);
        $black = $this->variant('4511338002490');
        $taxedTraining = new QuoteLineData(
            description: 'Training',
            quantity: 1,
            unit_price_native: 50.0,
            tax_rate: 0.18,
            tax_amount_native: 9.0,
        );
        $quote = $this->acceptedQuote($this->customer, [$this->product($black, 6, 2.90), $taxedTraining]);
        $salesOrder = new ConvertQuoteToSalesOrderAction($quote, $this->user)->execute();
        Queue::fake();
        new ConfirmSalesOrderAction($salesOrder, feasibilityConfirmed: true)->execute();

        $order = new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();
        new CreateClientOrderFromSalesOrderAction($salesOrder->fresh())->execute();

        $invoices = Invoice::query()->where('order_id', $order->getId())->get();
        $this->assertCount(1, $invoices, 'Running it again makes no second invoice.');
        $invoice = $invoices->first();
        $this->assertSame(InvoiceDocumentStatusEnum::DRAFT, $invoice->document_status);
        $this->assertSame($quote->getId(), (int) $invoice->quote_id);
        $this->assertSame($this->customer->getId(), (int) $invoice->customer_organization_id);
        $this->assertSame($this->seller->getId(), (int) $invoice->companies_id, 'The invoice is the seller\'s.');
        $this->assertEqualsWithDelta(6 * 2.90 + 50 + 9, (float) $invoice->total_native, 0.001);
        $this->assertSame(2, $invoice->lines()->count(), 'The service is billed even though it is not ordered.');
        $this->assertSame([], FakeErpCatalog::$quotes);
    }

    public function testOnlyAnAcceptedQuoteOfStockedProductsIsConverted(): void
    {
        $black = $this->variant('4511338002490');
        $services = $this->acceptedQuote($this->customer, [$this->training()]);
        $anothersProduct = $this->acceptedQuote($this->customer, [
            new QuoteLineData(
                description: 'Not ours',
                quantity: 1,
                unit_price_native: 9.0,
                metadata: ['variant_id' => $this->foreignVariant()->getId()],
            ),
        ]);
        $notAccepted = $this->sentQuote($this->customer, [$this->product($black, 1, 2.90)]);

        $this->assertTrue($notAccepted->hasStockedProducts());
        $this->assertFalse(
            $anothersProduct->hasStockedProducts(),
            'The screen offered a sales order the conversion refuses.'
        );

        try {
            new ConvertQuoteToSalesOrderAction($services, $this->user)->execute();
            $this->fail('A quote of services became a sales order.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sells no stocked product', $e->getMessage());
        }

        try {
            new ConvertQuoteToSalesOrderAction($anothersProduct, $this->user)->execute();
            $this->fail('A product of another company\'s catalog was taken as stock to ship.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sells no stocked product', $e->getMessage());
        }

        $refused = new ConvertQuoteToSalesOrderTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->__invoke(quote_id: $notAccepted->getId());

        $this->assertFalse($refused['converted'], json_encode($refused));
        $this->assertSame(QuoteStatusEnum::ACCEPTED, $services->fresh()->status);
        $this->expectException(InvalidQuoteTransitionException::class);
        new ConvertQuoteToSalesOrderAction($notAccepted, $this->user)->execute();
    }

    public function testTheScreenConvertsAQuoteAndSeesWhatItBecame(): void
    {
        $black = $this->variant('4511338002490');
        $quote = $this->acceptedQuote($this->customer, [$this->product($black, 6, 2.90)]);
        $asSeller = ['X-Kanvas-Location' => $this->seller->defaultBranch->uuid];

        $converted = $this->graphQL('
            mutation ($id: ID!) {
                convertScribeQuoteToSalesOrder(id: $id) { id po_source document_status quote { id } }
            }', ['id' => $quote->getId()], headers: $asSeller)
            ->assertSuccessful()
            ->json('data.convertScribeQuoteToSalesOrder');

        $this->assertSame('ACCEPTED_QUOTE', $converted['po_source']);
        $this->assertSame('RECEIVED', $converted['document_status']);

        $this->graphQL('{ scribeSalesOrderStages(intake_only: true) { document_status count } }', headers: $asSeller)
            ->assertJsonPath('data.scribeSalesOrderStages', [['document_status' => 'RECEIVED', 'count' => 1]]);

        $this->graphQL('
            query ($number: Mixed) {
                scribeQuotes(where: { column: QUOTE_NUMBER, value: $number }) {
                    data { status has_stocked_products sales_order { id } }
                }
            }', ['number' => $quote->quote_number], headers: $asSeller)
            ->assertJsonPath('data.scribeQuotes.data.0', [
                'status' => 'CONVERTED',
                'has_stocked_products' => true,
                'sales_order' => ['id' => $converted['id']],
            ]);
    }

    private function product(Variants $variant, float $quantity, float $price): QuoteLineData
    {
        return new QuoteLineData(
            description: (string) $variant->name,
            quantity: $quantity,
            unit_price_native: $price,
            sku: $variant->sku,
            metadata: ['variant_id' => $variant->getId()],
        );
    }

    private function foreignVariant(): Variants
    {
        $ownedBy = [$this->kanvasApp->getId(), $this->clientCompany->getId(), $this->user->getId()];

        return VariantFactory::new()
            ->withProductId(ProductFactory::new()
                ->withAppId($ownedBy[0])
                ->withCompanyId($ownedBy[1])
                ->withUserId($ownedBy[2])
                ->create()
                ->getId())
            ->withAppId($ownedBy[0])
            ->withCompanyId($ownedBy[1])
            ->withUserId($ownedBy[2])
            ->create();
    }

    private function training(): QuoteLineData
    {
        return new QuoteLineData(description: 'Training', quantity: 1, unit_price_native: 50.0);
    }

    /**
     * @return array{0: Organization, 1: People}
     */
    private function walkInCustomer(): array
    {
        $base = [
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->seller->getId(),
            'users_id' => $this->user->getId(),
        ];

        return [
            Organization::create([...$base, 'name' => 'Walk In ' . uniqid()]),
            People::create([...$base, 'name' => 'Walk In Buyer', 'firstname' => 'Walk', 'lastname' => 'In']),
        ];
    }

    /**
     * @param list<QuoteLineData> $lines
     */
    private function acceptedQuote(Organization $customer, array $lines, ?People $contact = null): Quote
    {
        return new AcceptQuoteAction($this->sentQuote($customer, $lines, $contact), $this->user)->execute();
    }

    /**
     * @param list<QuoteLineData> $lines
     */
    private function sentQuote(Organization $customer, array $lines, ?People $contact = null): Quote
    {
        $draft = new CreateQuoteAction(
            data: new QuoteData(
                app: $this->kanvasApp,
                company: $this->seller,
                billable: $customer,
                lines: new DataCollection(QuoteLineData::class, $lines),
                currency: 'USD',
                fx_rate_to_base: 1.0,
                contact: $contact,
            ),
            user: $this->user,
        )->execute();

        return new SendQuoteAction(quote: $draft, billable: $customer, user: $this->user)->execute();
    }
}
