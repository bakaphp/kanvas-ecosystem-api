<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SubmitCustomerPoTool;
use Kanvas\Inventory\Products\Factories\ProductFactory;
use Kanvas\Inventory\Variants\Factories\VariantFactory;
use Kanvas\Scribe\SalesOrders\Actions\ResolveSalesOrderDifferencesAction;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Souk\Orders\Models\Order;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\Scribe\SalesOrders\Intake\Fakes\FakeErpCatalog;
use Tests\TestCase;

/**
 * What a screen does with a customer PO the agent tools already do: settle a line and follow the ERP quote.
 * Serial: the ERP choice is an app setting.
 */
#[Group('serial')]
class CustomerPoScreenTest extends TestCase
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

    private const string RESOLVE = '
        mutation ($id: ID!, $line: Int!, $variant: ID, $drop: Boolean, $pack: Int) {
            resolveScribeCustomerPoLine(
                id: $id
                line: $line
                variant_id: $variant
                drop: $drop
                units_per_pack: $pack
            ) {
                open_differences_count
                lines_count
                lines { variant { id } }
                erp_quote { status }
            }
        }';

    private const string RESEND = '
        mutation ($id: ID!) {
            resendScribeCustomerPoQuote(id: $id) {
                order { id }
                erp_quote { status number error at }
            }
        }';

    private const string ADJUST = '
        mutation ($id: ID!, $operations: [ScribeCustomerPoLineChangeInput!]!, $reason: String) {
            adjustScribeCustomerPoLines(id: $id, operations: $operations, reason: $reason) {
                order_total
                lines_count
                open_differences_count
                differences { key po_value quote_value resolution }
                lines { quantity unit_price variant { id } match }
                intake { line_changes { op line sku quantity_from quantity_to by reason } }
            }
        }';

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

    public function testAPersonPicksOneOfTheProductsThatShareTheLinesCode(): void
    {
        $set = $this->variant('4511338063217');
        $promo = $this->variant('4511338063217');
        $salesOrder = $this->submit([
            ['upc' => $set->barcode, 'quantity' => 1, 'quantity_unit' => 'unit', 'unit_price' => 2.90],
        ]);

        $row = $this->asSeller('
            query ($number: Mixed) {
                scribeSalesOrders(where: { column: ORDER_NUMBER, value: $number }) {
                    data { open_differences_count first_lines { match } }
                }
            }', ['number' => $salesOrder->order_number])->assertSuccessful()->json('data.scribeSalesOrders.data.0');

        $this->assertSame(1, $row['open_differences_count']);
        $this->assertEqualsCanonicalizing(
            [$set->getId(), $promo->getId()],
            array_column($row['first_lines'][0]['match']['candidates'], 'variant_id'),
            'The screen offers the products that share the code.'
        );

        $pick = ['id' => $salesOrder->getId(), 'line' => 1, 'variant' => $promo->getId()];
        $resolved = $this->asSeller(self::RESOLVE, $pick)
            ->assertSuccessful()
            ->json('data.resolveScribeCustomerPoLine');

        $this->assertSame(0, $resolved['open_differences_count']);
        $this->assertSame((string) $promo->getId(), $resolved['lines'][0]['variant']['id']);
        $this->assertNull($resolved['erp_quote'], 'There is no quote to expect before the PO is confirmed.');
    }

    public function testALineIsDroppedFromTheScreen(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 2.90],
            [
                'description' => 'Something we do not sell',
                'quantity' => 1,
                'quantity_unit' => 'unit',
                'unit_price' => 1.00,
            ],
        ]);
        $drop = ['id' => $salesOrder->getId(), 'line' => 2, 'drop' => true];

        $this->asSeller(self::RESOLVE, [...$drop, 'pack' => 0])
            ->assertGraphQLErrorMessage('A pack size or a quantity has to be more than zero.');

        $dropped = $this->asSeller(self::RESOLVE, $drop)
            ->assertSuccessful()
            ->json('data.resolveScribeCustomerPoLine');

        $this->assertSame(['open_differences_count' => 0, 'lines_count' => 1], array_slice($dropped, 0, 2));
    }

    public function testOnlyTheSellerSettlesItsLinesAndOnlyWithItsOwnProducts(): void
    {
        $salesOrder = $this->submit([
            ['description' => 'Something we do not sell', 'quantity' => 1, 'quantity_unit' => 'unit'],
        ]);
        $foreign = VariantFactory::new()
            ->withProductId(ProductFactory::new()
                ->withAppId($this->kanvasApp->getId())
                ->withCompanyId($this->clientCompany->getId())
                ->withUserId($this->user->getId())
                ->create()
                ->getId())
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->clientCompany->getId())
            ->withUserId($this->user->getId())
            ->create();

        $line = ['id' => $salesOrder->getId(), 'line' => 1];
        $fromAnotherCompany = $this->graphQL(self::RESOLVE, [...$line, 'drop' => true]);
        $withAnothersProduct = $this->asSeller(self::RESOLVE, [...$line, 'variant' => $foreign->getId()]);

        $this->assertNotEmpty($fromAnotherCompany->json('errors'));
        $this->assertNotEmpty($withAnothersProduct->json('errors'));
        $this->assertSame(['line_1_product'], $salesOrder->fresh()->openDifferenceKeys());
        $this->assertSame(1, $salesOrder->lines()->count());
    }

    public function testTheQuoteIsShownWaitingThenRefusedThenSentAgain(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 6, 'quantity_unit' => 'units', 'unit_price' => 2.90],
        ]);
        $salesOrder->signature_checklist = ['authorized_signer' => true];
        $salesOrder->saveOrFail();
        $id = ['id' => $salesOrder->getId()];
        Queue::fake();

        $this->asSeller('
            mutation ($id: ID!) {
                confirmScribeSalesOrder(id: $id, feasibility_confirmed: true) { erp_quote { status number } }
            }', $id)
            ->assertJsonPath('data.confirmScribeSalesOrder.erp_quote', ['status' => 'PENDING', 'number' => null]);

        FakeErpCatalog::$refuseQuote = 'Customer is on credit hold';
        $this->asSeller(self::RESEND, $id)->assertGraphQLErrorMessage('Customer is on credit hold');

        $failed = $this->asSeller('{
            scribeSalesOrders(where: { column: ERP_QUOTE_STATUS, value: "failed" }) {
                data { order_number erp_quote { status number error at } }
            }
        }')->json('data.scribeSalesOrders.data');

        $this->assertSame(
            [$salesOrder->order_number],
            array_column($failed, 'order_number'),
            'The failed ones are a list.'
        );
        $refused = $failed[0]['erp_quote'];

        $this->assertSame(
            ['status' => 'FAILED', 'number' => null, 'error' => 'Customer is on credit hold'],
            array_slice($refused, 0, 3)
        );
        $this->assertNotNull($refused['at']);

        FakeErpCatalog::$refuseQuote = null;
        $sent = $this->asSeller(self::RESEND, $id)->assertSuccessful()->json('data.resendScribeCustomerPoQuote');

        $this->assertSame('SENT', $sent['erp_quote']['status']);
        $this->assertSame('EST-' . $sent['order']['id'], $sent['erp_quote']['number']);
        $this->assertNull($sent['erp_quote']['error']);
        $this->assertSame(
            1,
            Order::query()->where('companies_id', $this->clientCompany->getId())->count(),
            'Sending again reuses the client order.'
        );
    }

    public function testOneAnswerSettlesEveryPriceAndLeavesALineWithNoProductOpen(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 3.10]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 3.50],
            ['upc' => $blender->barcode, 'quantity' => 2, 'quantity_unit' => 'units', 'unit_price' => 3.50],
            ['description' => 'Something we do not sell', 'quantity' => 1, 'quantity_unit' => 'unit'],
        ]);
        $resolveAll = '
            mutation ($id: ID!, $keys: [String!], $resolution: String!) {
                resolveScribeSalesOrderDifferences(id: $id, keys: $keys, resolution: $resolution) {
                    open_differences_count
                    differences { key resolution }
                }
            }';
        $answer = ['id' => $salesOrder->getId(), 'resolution' => 'Billed at our price'];

        $this->asSeller($resolveAll, [...$answer, 'keys' => ['line_1_unit_price', 'line_3_product']])
            ->assertGraphQLErrorMessage(
                'line_3_product is a line with no product: say which product it is, or drop the line.'
            );
        $this->assertSame(3, $salesOrder->fresh()->open_differences_count, 'All of them or none.');

        $settled = $this->asSeller($resolveAll, $answer)
            ->assertSuccessful()
            ->json('data.resolveScribeSalesOrderDifferences');

        $this->assertSame(1, $settled['open_differences_count']);
        $this->assertSame(
            [
                'line_1_unit_price' => 'Billed at our price',
                'line_2_unit_price' => 'Billed at our price',
                'line_3_product' => null,
            ],
            array_column($settled['differences'], 'resolution', 'key')
        );
    }

    public function testAPriceAnswerFromTheScreenRewritesTheLineAndTheTotal(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 3.10]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 3.50],
            ['upc' => $blender->barcode, 'quantity' => 2, 'quantity_unit' => 'units', 'unit_price' => 3.50],
            ['description' => 'Something we do not sell', 'quantity' => 1, 'quantity_unit' => 'unit'],
        ]);
        $priced = '
            mutation ($id: ID!, $keys: [String!], $price: ScribeDifferencePrice) {
                resolveScribeSalesOrderDifferences(id: $id, keys: $keys, price: $price) {
                    order_total
                    open_differences_count
                    differences { key resolution }
                    lines { unit_price line_total }
                }
            }';
        $id = $salesOrder->getId();

        $this->asSeller($priced, ['id' => $id, 'keys' => ['line_3_product'], 'price' => 'CUSTOMER'])
            ->assertGraphQLErrorMessage(
                'line_3_product is a line with no product: say which product it is, or drop the line.'
            );

        $customer = $this->asSeller($priced, ['id' => $id, 'keys' => ['line_1_unit_price'], 'price' => 'CUSTOMER'])
            ->assertSuccessful()
            ->json('data.resolveScribeSalesOrderDifferences');

        $this->assertEqualsWithDelta(3.50, (float) $customer['lines'][0]['unit_price'], 0.0001);
        $this->assertEqualsWithDelta(10.50, (float) $customer['lines'][0]['line_total'], 0.0001);
        $this->assertEqualsWithDelta(
            3.10,
            (float) $customer['lines'][1]['unit_price'],
            0.0001,
            'An unnamed line keeps our price.'
        );
        $this->assertEqualsWithDelta(
            10.50 + 6.20 + (float) $customer['lines'][2]['line_total'],
            (float) $customer['order_total'],
            0.0001
        );

        $ours = $this->asSeller($priced, ['id' => $id, 'price' => 'OURS'])
            ->assertSuccessful()
            ->json('data.resolveScribeSalesOrderDifferences');

        $this->assertSame($customer['order_total'], $ours['order_total'], 'Our price changes nothing.');
        $this->assertSame(1, $ours['open_differences_count'], 'A price answer settles prices only.');
        $this->assertSame(
            [
                'line_1_unit_price' => 'Billed at the customer\'s price',
                'line_2_unit_price' => 'Billed at our price',
                'line_3_product' => null,
            ],
            array_column($ours['differences'], 'resolution', 'key')
        );
    }

    public function testANewQuantityKeepsTheCustomersPriceAndAddsUpAgain(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 3.10]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 3.50],
            ['upc' => $blender->barcode, 'quantity' => 2, 'quantity_unit' => 'units', 'unit_price' => 3.10],
        ]);
        $this->asSeller(
            'mutation ($id: ID!) {
                resolveScribeSalesOrderDifference(id: $id, key: "line_1_unit_price", price: CUSTOMER) { id }
            }',
            ['id' => $salesOrder->getId()]
        )->assertSuccessful();

        $adjusted = $this->asSeller(self::ADJUST, [
            'id' => $salesOrder->getId(),
            'operations' => [['op' => 'UPDATE', 'line' => 1, 'quantity' => 6]],
        ])->assertSuccessful()->json('data.adjustScribeCustomerPoLines');

        $line = $adjusted['lines'][0];
        $this->assertEqualsWithDelta(6.0, (float) $line['quantity'], 0.0001);
        $this->assertEqualsWithDelta(
            3.50,
            (float) $line['unit_price'],
            0.0001,
            'Still the customer\'s price.'
        );
        $this->assertSame('customer', $line['match']['price_billed']);
        $this->assertSame('2.9', $line['match']['our_price']);
        $this->assertEqualsWithDelta(6 * 3.50 + 2 * 3.10, (float) $adjusted['order_total'], 0.0001);
    }

    public function testLinesAreAddedChangedAndRemovedInOneGo(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $red = $this->variant('4511338002506');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 2.90, $red->barcode => 3.10]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 1, 'quantity_unit' => 'box - 3 items', 'unit_price' => 2.90],
            ['upc' => $blender->barcode, 'quantity' => 2, 'quantity_unit' => 'units', 'unit_price' => 2.90],
        ]);

        $adjusted = $this->asSeller(self::ADJUST, [
            'id' => $salesOrder->getId(),
            'reason' => 'Customer called',
            'operations' => [
                ['op' => 'ADD', 'variant_id' => $red->getId(), 'quantity' => 4],
                ['op' => 'UPDATE', 'line' => 1, 'quantity' => 6],
                ['op' => 'REMOVE', 'line' => 2],
            ],
        ])->assertSuccessful()->json('data.adjustScribeCustomerPoLines');

        $this->assertSame(2, $adjusted['lines_count']);
        $this->assertEqualsWithDelta(6 * 2.90 + 4 * 3.10, (float) $adjusted['order_total'], 0.001);
        $this->assertSame(0, $adjusted['open_differences_count']);

        [$changed, $added] = $adjusted['lines'];
        $this->assertSame(6.0, (float) $changed['quantity']);
        $this->assertSame(
            'box - 3 items',
            $changed['match']['line']['quantity_unit'],
            'What the customer wrote stays.'
        );
        $this->assertContains('quantity_changed', $changed['match']['flags']);
        $this->assertSame((string) $red->getId(), $added['variant']['id']);
        $this->assertSame(3.10, (float) $added['unit_price'], 'A person never types the price.');
        $this->assertSame(3, $added['match']['position']);
        $this->assertContains('added_by_seller', $added['match']['flags']);

        $this->assertSame(
            [
                ['ADD', 3, null, 4, 'Customer called'],
                ['UPDATE', 1, 3, 6, 'Customer called'],
                ['REMOVE', 2, 2, null, 'Customer called'],
            ],
            array_map(
                static fn (array $change): array => [
                    $change['op'],
                    $change['line'],
                    $change['quantity_from'],
                    $change['quantity_to'],
                    $change['reason'],
                ],
                $adjusted['intake']['line_changes']
            )
        );
        $this->assertNotSame('', $adjusted['intake']['line_changes'][0]['by']);

        $again = $this->asSeller(self::ADJUST, [
            'id' => $salesOrder->getId(),
            'operations' => [
                ['op' => 'REMOVE', 'line' => 3],
                ['op' => 'ADD', 'variant_id' => $blender->getId(), 'quantity' => 1],
            ],
        ])->assertSuccessful()->json('data.adjustScribeCustomerPoLines');

        $this->assertSame(
            [1, 4],
            array_column(array_column($again['lines'], 'match'), 'position'),
            'A new line never takes the number of a removed one.'
        );
    }

    public function testAChangeThatCannotBeMadeLeavesEveryLineAsItWas(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 2.90],
            ['upc' => $blender->barcode, 'quantity' => 2, 'quantity_unit' => 'units', 'unit_price' => 2.90],
        ]);
        $id = ['id' => $salesOrder->getId()];
        $refused = [
            'Line 9 is not on this PO.' => [
                ['op' => 'REMOVE', 'line' => 1],
                ['op' => 'UPDATE', 'line' => 9, 'quantity' => 1],
            ],
            'A quantity has to be more than zero.' => [['op' => 'UPDATE', 'line' => 1, 'quantity' => 0]],
            'A PO needs at least one line: cancel the order instead.' => [
                ['op' => 'REMOVE', 'line' => 1],
                ['op' => 'REMOVE', 'line' => 2],
            ],
            "{$black->sku} is already on line 1: change its quantity instead." => [
                ['op' => 'ADD', 'variant_id' => $black->getId(), 'quantity' => 1],
            ],
        ];

        foreach ($refused as $message => $operations) {
            $this->asSeller(self::ADJUST, [...$id, 'operations' => $operations])
                ->assertGraphQLErrorMessage($message);
        }

        $this->assertSame(
            ['3.000000', '2.000000'],
            $salesOrder->lines()->orderBy('line_number')->pluck('quantity')->all()
        );
        $this->assertSame([], $salesOrder->fresh()->intake()['line_changes']);
    }

    public function testAQuantityOffTheMinimumAsksForAPersonAndAGoodOneSettlesIt(): void
    {
        $set = $this->variant('4511338052679');
        $set->addAttributes($this->user, [['name' => 'minimum_order_quantity', 'value' => 6]]);
        $unknown = ['description' => 'Something we do not sell', 'quantity' => 1, 'quantity_unit' => 'unit'];
        $this->clientPrices([$set->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $set->barcode, 'quantity' => 6, 'quantity_unit' => 'units', 'unit_price' => 2.90],
            $unknown,
        ]);
        $id = ['id' => $salesOrder->getId()];
        $quantity = static fn (float $to): array => [['op' => 'UPDATE', 'line' => 1, 'quantity' => $to]];
        $differences = static fn (array $order): array => array_column($order['differences'], null, 'key');

        $off = $this->asSeller(self::ADJUST, [...$id, 'operations' => $quantity(3)])
            ->assertSuccessful()
            ->json('data.adjustScribeCustomerPoLines');

        $this->assertSame(
            ['key' => 'line_1_quantity', 'po_value' => '6 units', 'quote_value' => '3 each, sold in multiples of 6'],
            array_slice($differences($off)['line_1_quantity'], 0, 3)
        );
        $this->assertNull($differences($off)['line_1_quantity']['resolution']);

        $settled = $this->asSeller(self::ADJUST, [
            ...$id,
            'operations' => [...$quantity(12), ['op' => 'REMOVE', 'line' => 2]],
        ])->assertSuccessful()->json('data.adjustScribeCustomerPoLines');

        $this->assertSame(0, $settled['open_differences_count']);
        $this->assertStringStartsWith(
            'Quantity set to 12 by ',
            $differences($settled)['line_1_quantity']['resolution']
        );
        $this->assertStringStartsWith('Removed by ', $differences($settled)['line_2_product']['resolution']);

        $this->asSeller('mutation ($id: ID!) { cancelScribeSalesOrder(id: $id) { id } }', $id)->assertSuccessful();
        $this->asSeller(self::ADJUST, [...$id, 'operations' => $quantity(6)])
            ->assertGraphQLErrorMessage('Only a customer PO still being reviewed can be changed this way.');
    }

    public function testStockIsCountedAcrossEveryLineOfAProduct(): void
    {
        $black = $this->variant('4511338002490', stock: 10);
        $this->clientPrices([$black->barcode => 2.90]);
        $line = ['upc' => $black->barcode, 'quantity' => 6, 'quantity_unit' => 'units', 'unit_price' => 2.90];
        $salesOrder = $this->submit([$line, $line]);
        $stockAfter = fn (array $operation): array => $this->stockOf(
            $this->asSeller(self::ADJUST, ['id' => $salesOrder->getId(), 'operations' => [$operation]])
                ->assertSuccessful()
                ->json('data.adjustScribeCustomerPoLines.differences'),
            2
        );
        $quantity = static fn (int $line, float $to): array => ['op' => 'UPDATE', 'line' => $line, 'quantity' => $to];

        $stillShort = $stockAfter($quantity(2, 5));
        $this->assertSame('4 of 5 each in stock', $stillShort['quote_value']);
        $this->assertNull($stillShort['resolution']);

        $this->assertStringStartsWith('In stock after a change by ', $stockAfter($quantity(1, 2))['resolution']);
        $sibling = $salesOrder->lines()->get()->firstWhere('match.position', 2)->match;
        $this->assertNotContains('short', $sibling['flags']);
        $this->assertEquals(5, $sibling['allocated_quantity']);

        $shortAgain = $stockAfter($quantity(1, 9));
        $this->assertSame('1 of 5 each in stock', $shortAgain['quote_value']);
        $this->assertNull($shortAgain['resolution']);

        new ResolveSalesOrderDifferencesAction($salesOrder->refresh(), [$shortAgain['key']], 'go on')->execute();

        $this->assertStringStartsWith('go on', $stockAfter($quantity(2, 5))['resolution']);
        $this->assertStringStartsWith('go on', $stockAfter(['op' => 'REMOVE', 'line' => 1])['resolution']);
    }

    public function testAShortageTheReviewNeverHeldIsHeldAfterAChangeToItsProduct(): void
    {
        $black = $this->variant('4511338002490', stock: 10);
        $this->clientPrices([$black->barcode => 2.90]);
        $line = ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 2.90];
        $salesOrder = $this->submit([$line, $line]);
        $black->variantWarehouses()->where('warehouses_id', $this->warehouse->getId())->update(['quantity' => 2]);

        $differences = array_column(
            $this->asSeller(self::ADJUST, [
                'id' => $salesOrder->getId(),
                'operations' => [['op' => 'UPDATE', 'line' => 2, 'quantity' => 1]],
            ])->assertSuccessful()->json('data.adjustScribeCustomerPoLines.differences'),
            null,
            'key'
        );

        $this->assertSame('2 of 3 each in stock', $differences['line_1_stock']['quote_value']);
        $this->assertNull($differences['line_1_stock']['resolution']);

        try {
            new ResolveSalesOrderDifferencesAction($salesOrder->refresh(), [], 'fine by us')->execute();
            $this->fail('A blanket answer took a stock shortage.');
        } catch (ValidationException) {
            $this->assertContains('line_1_stock', $salesOrder->refresh()->openDifferenceKeys());
        }
    }

    public function testABatchKeepsTheStockAnswerTheFinalLinesStillSupport(): void
    {
        $black = $this->variant('4511338002490', stock: 10);
        $this->clientPrices([$black->barcode => 2.90]);
        $line = static fn (int $quantity): array => [
            'upc' => $black->barcode,
            'quantity' => $quantity,
            'quantity_unit' => 'units',
            'unit_price' => 2.90,
        ];
        $salesOrder = $this->submit([$line(3), $line(3), $line(6)]);
        new ResolveSalesOrderDifferencesAction($salesOrder, ['line_3_stock'], 'go on')->execute();

        $differences = array_column(
            $this->asSeller(self::ADJUST, ['id' => $salesOrder->getId(), 'operations' => [
                ['op' => 'UPDATE', 'line' => 1, 'quantity' => 4],
                ['op' => 'UPDATE', 'line' => 2, 'quantity' => 2],
            ]])->assertSuccessful()->json('data.adjustScribeCustomerPoLines.differences'),
            null,
            'key'
        );

        $this->assertStringStartsWith('go on', $differences['line_3_stock']['resolution']);
    }

    public function testAnAnswerToAShortageDoesNotOutliveWhatWasChecked(): void
    {
        $black = $this->variant('4511338002490', stock: 5);
        $this->clientPrices([$black->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 6, 'quantity_unit' => 'units', 'unit_price' => 2.90],
        ]);
        $resolutionAt = fn (int $quantity): ?string => $this->stockOf(
            $this->asSeller(self::ADJUST, ['id' => $salesOrder->getId(), 'operations' => [
                ['op' => 'UPDATE', 'line' => 1, 'quantity' => $quantity],
            ]])->assertSuccessful()->json('data.adjustScribeCustomerPoLines.differences'),
            1
        )['resolution'];
        $answer = fn () => new ResolveSalesOrderDifferencesAction(
            $salesOrder->refresh(),
            [$this->stockOf($salesOrder->differences(), 1)['key']],
            'go on'
        )->execute();

        $answer();
        $this->assertStringStartsWith('go on', $resolutionAt(5));
        $this->assertNull($resolutionAt(6), 'The same shortage is back after stock covered the line.');

        try {
            new ResolveSalesOrderDifferencesAction($salesOrder->refresh(), ['line_1_stock'], 'go on')->execute();
            $this->fail('An answer to the old shortage was taken for the new one.');
        } catch (ValidationException) {
            $this->assertNotSame([], $salesOrder->refresh()->openDifferenceKeys());
        }

        $this->assertStringStartsWith('In stock after a change by ', $resolutionAt(5));
        $this->assertNull($resolutionAt(6));

        $answer();
        $review = $salesOrder->refresh()->review;
        $review['differences'][0]['checked'][2]++;
        $salesOrder->review = $review;
        $salesOrder->saveOrFail();

        $this->assertNull($resolutionAt(6), 'Checked in another warehouse than the one holding the line now.');
    }

    public function testAShortageIsAskedAgainOnAnyChangeAndClosedWhenStockArrives(): void
    {
        $black = $this->variant('4511338002490', stock: 0);
        $this->clientPrices([$black->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 1.001, 'quantity_unit' => 'units', 'unit_price' => 2.90],
        ]);
        $stockAfter = fn (float $to): array => $this->stockOf(
            $this->asSeller(self::ADJUST, [
                'id' => $salesOrder->getId(),
                'operations' => [['op' => 'UPDATE', 'line' => 1, 'quantity' => $to]],
            ])->assertSuccessful()->json('data.adjustScribeCustomerPoLines.differences'),
            1
        );

        new ResolveSalesOrderDifferencesAction($salesOrder->refresh(), ['line_1_stock'], 'go on')->execute();

        $changed = $stockAfter(1.004);
        $this->assertSame('line_1_stock_2', $changed['key']);
        $this->assertNull($changed['resolution']);

        $black->variantWarehouses()->where('warehouses_id', $this->warehouse->getId())->update(['quantity' => 10]);

        $this->assertStringStartsWith('In stock after a change by ', $stockAfter(2)['resolution']);
    }

    public function testASettledLineSharesTheStockOfTheProductAlreadyOnThePo(): void
    {
        $black = $this->variant('4511338002490', stock: 10);
        $this->clientPrices([$black->barcode => 2.90]);
        $salesOrder = $this->submit([
            ['upc' => $black->barcode, 'quantity' => 6, 'quantity_unit' => 'units', 'unit_price' => 2.90],
            ['description' => 'The same marker again', 'quantity' => 6, 'quantity_unit' => 'units'],
        ]);

        $this->asSeller(self::RESOLVE, ['id' => $salesOrder->getId(), 'line' => 2, 'variant' => $black->getId()])
            ->assertSuccessful();

        $differences = array_column($salesOrder->refresh()->differences(), null, 'key');
        $this->assertSame('4 of 6 each in stock', $differences['line_2_stock']['quote_value']);
    }

    /**
     * @param list<array<string, mixed>> $differences
     * @return array<string, mixed>
     */
    private function stockOf(array $differences, int $line): array
    {
        return array_find(
            $differences,
            static fn (array $difference): bool => CustomerPoReviewService::isStock($difference['key'])
                && CustomerPoReviewService::positionOf($difference['key']) === $line
        );
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function submit(array $lines): SalesOrder
    {
        CustomerPoDocumentAgent::fake([['buyer_name' => $this->customer->name, 'lines' => $lines]]);

        $submitted = new SubmitCustomerPoTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->__invoke(po_text: 'a purchase order');

        $this->assertTrue($submitted['success'], json_encode($submitted));

        return SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
    }

    private function asSeller(string $query, array $variables = []): TestResponse
    {
        return $this->graphQL($query, $variables, headers: [
            'X-Kanvas-Location' => $this->seller->defaultBranch->uuid,
        ]);
    }
}
