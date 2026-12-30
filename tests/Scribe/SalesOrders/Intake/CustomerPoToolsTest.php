<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AdjustCustomerPoLinesTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindCustomerOrderTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ResolveCustomerPoLineTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ResolvePoDifferenceTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SendCustomerPoQuoteTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SubmitCustomerPoTool;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoLineMatcher;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Services\SalesOrderValidityService;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use RuntimeException;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\Scribe\SalesOrders\Intake\Fakes\FakeErpCatalog;
use Tests\TestCase;

/**
 * The agent's door into the intake: a PO typed in a message becomes a sales order, a line the catalog could not
 * match is settled on the person's word, and the customer's code is remembered for next time. Serial: the ERP
 * choice is an app setting.
 */
#[Group('serial')]
class CustomerPoToolsTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'commerce', 'crm', 'social', 'accounting'];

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

    public function testAPoTypedInAMessageBecomesASalesOrderAndAnUnknownLineIsResolved(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 2.90]);

        CustomerPoDocumentAgent::fake([[
            'po_number' => '3848',
            'buyer_name' => $this->customer->name,
            'lines' => [
                ['customer_code' => 'CM100-S', 'upc' => $black->barcode, 'quantity' => 2, 'quantity_unit' => 'boxes - 6 items', 'unit_price' => 2.90],
                ['customer_code' => 'CM0-S', 'description' => 'COLORLESS BLENDER', 'quantity' => 2, 'quantity_unit' => 'boxes - 6 items', 'unit_price' => 2.90],
            ],
        ]]);

        $submitted = $this->submitTool()->__invoke(po_text: "PO 3848\nCM100-S 2 boxes\nCM0-S 2 boxes");

        $this->assertTrue($submitted['success'], json_encode($submitted));
        $this->assertSame('3848', $submitted['po_number']);
        $this->assertSame(['line_2_product'], array_column($submitted['open_differences'], 'key'));
        $received = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
        $this->assertSame('chat', $received->intake_source);
        $this->assertSame(1, $received->open_differences_count);

        $resolved = $this->resolveTool()->__invoke(
            sales_order_id: $submitted['sales_order_id'],
            line: 2,
            product_code: $blender->sku,
        );

        $this->assertTrue($resolved['success'], json_encode($resolved));
        $this->assertSame([], $resolved['open_differences']);

        $salesOrder = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
        $this->assertSame(0, $salesOrder->open_differences_count, 'The count follows the review on every save.');
        $blenderLine = $salesOrder->lines()->where('inventory_variant_id', $blender->getId())->firstOrFail();
        $this->assertSame(6.0, (float) $blenderLine->quantity, '"2 boxes - 6 items" is 6 eaches in all.');
        $this->assertEqualsWithDelta(34.80, (float) $salesOrder->order_total, 0.001);
        $this->assertSame(
            $blender->getId(),
            $this->customer->fresh()->get(CustomerPoLineMatcher::REFERENCES_FIELD)['cm0-s']['variant_id'],
            'The code is remembered on the client\'s organization, in the seller\'s books.'
        );
    }

    public function testOneAnswerCoversTheStockShortagesNamedAndNoOther(): void
    {
        $black = $this->variant('4511338002490', stock: 0);
        $blender = $this->variant('4511338002483', stock: 0);
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 2.90]);

        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [
                ['upc' => $black->barcode, 'quantity' => 6, 'unit_price' => 2.90, 'line_total' => 17.40],
                ['upc' => $blender->barcode, 'quantity' => 6, 'unit_price' => 1.00, 'line_total' => 6.00],
            ],
        ]]);

        $submitted = $this->submitTool()->__invoke(po_text: 'two black markers and two blenders');
        $orderNumber = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail()->order_number;
        $tool = new ResolvePoDifferenceTool()->withContext($this->kanvasApp, $this->seller, $this->user);

        $one = $tool->__invoke(order_number: $orderNumber, key: 'line_1_stock', resolution: 'go on anyway');

        $this->assertContains('line_2_stock', $one['open_differences'], 'A shortage not named stays open.');

        $both = $tool->__invoke(
            order_number: $orderNumber,
            key: 'line_1_stock, line_2_stock',
            resolution: 'go on anyway'
        );

        $this->assertTrue($both['resolved'], json_encode($both));
        $this->assertSame(['line_2_unit_price'], $both['open_differences']);
        $this->assertSame(
            ['line_2_unit_price'],
            SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail()->openDifferenceKeys()
        );
    }

    public function testALineCanBeDropped(): void
    {
        $black = $this->variant('4511338002490');

        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [
                ['upc' => $black->barcode, 'quantity' => 3, 'unit_price' => 2.90],
                ['description' => 'Something we do not sell', 'quantity' => 1, 'unit_price' => 1.00],
            ],
        ]]);

        $submitted = $this->submitTool()->__invoke(po_text: 'three black markers and something else');
        $dropped = $this->resolveTool()->__invoke(sales_order_id: $submitted['sales_order_id'], line: 2, drop: true);

        $this->assertTrue($dropped['success'], json_encode($dropped));
        $this->assertSame(1, SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail()->lines()->count());
    }

    public function testALabelOfZeroItemsLeavesTheQuantityAsWritten(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [[
                'upc' => $black->barcode,
                'quantity' => 2,
                'quantity_unit' => 'boxes - 0 items',
                'unit_price' => 2.90,
            ]],
        ]]);

        $submitted = $this->submitTool()->__invoke(po_text: 'two boxes of black');

        $this->assertTrue($submitted['success'], json_encode($submitted));
        $line = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail()->lines()->sole();
        $this->assertSame(2.0, (float) $line->quantity);
        $this->assertSame(['line_1_quantity'], array_column($submitted['open_differences'], 'key'));
    }

    public function testAPoTheOrderRefusesIsToldToThePersonInsteadOfEndingTheChat(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [
                ['upc' => $black->barcode, 'quantity' => 1, 'unit_price' => 2.90],
                ['description' => 'Early order discount', 'quantity' => 1, 'unit_price' => -5.00],
            ],
        ]]);

        $submitted = $this->submitTool()->__invoke(po_text: 'one black marker, five off');

        $this->assertFalse($submitted['success']);
        $this->assertStringContainsString('Early order discount', $submitted['error']);
    }

    public function testAPoOfAFileThatCouldNotBeRegisteredIsAFailureNotANoOp(): void
    {
        $described = new ReflectionMethod(SubmitCustomerPoTool::class, 'describe')->invoke(
            $this->submitTool(),
            CustomerPoIntakeResult::failed(new RuntimeException('boom'))
        );

        $this->assertFalse($described['success'], json_encode($described));
        $this->assertStringContainsString('Send it again', $described['error']);
        $this->assertStringNotContainsString('boom', json_encode($described));

        $refused = new ReflectionMethod(SubmitCustomerPoTool::class, 'describe')->invoke(
            $this->submitTool(),
            CustomerPoIntakeResult::failed(new ValidationException('The price cannot be negative.'))
        );

        $this->assertFalse($refused['success']);
        $this->assertStringContainsString('what the PO needs', json_encode($refused));
    }

    public function testAnEmailOfSeveralPosSaysWhichWereRefused(): void
    {
        $black = $this->variant('4511338002490');
        $discount = fn (string $amount): string => $this->csv([
            [$black->barcode, 'Black', 1, '2.90', '2.90'],
            ['4511338009999', 'Early order discount', 1, $amount, $amount],
        ]);
        $contents = [
            'refused.csv' => $discount('-5.00'),
            'good.csv' => $this->csv([[$black->barcode, 'Black', 6, '2.90', '17.40']]),
            'refused-too.csv' => $discount('-7.00'),
        ];
        SafeUrlFetcher::fake(fn (string $url): string => $contents[basename($url)]);

        $mixed = $this->submitEmailed(['refused.csv', 'good.csv']);

        $this->assertTrue($mixed['success'], json_encode($mixed));
        $this->assertStringContainsString('No sales order was created for: refused.csv.', $mixed['note']);
        $this->assertSame([false, true], array_column($mixed['pos'], 'success'));

        $refused = $this->submitEmailed(['refused.csv', 'refused-too.csv']);

        $this->assertFalse($refused['success'], json_encode($refused));
        $this->assertSame(['refused.csv', 'refused-too.csv'], array_column($refused['pos'], 'file'));
    }

    public function testAnEmailWhosePosAllNeedAPersonIsNotASuccess(): void
    {
        SafeUrlFetcher::fake(fn (string $url): string => $this->csv([[
            '4511338002490',
            basename($url),
            0,
            '2.90',
            '0.00',
        ]]));

        $submitted = $this->submitEmailed(['first.csv', 'second.csv']);

        $this->assertFalse($submitted['success'], json_encode($submitted));
        $this->assertSame(['first.csv', 'second.csv'], array_column($submitted['pos'], 'file'));
    }

    public function testAFileOfAnotherCompanyOnTheMessageIsNotRead(): void
    {
        SafeUrlFetcher::fake(fn (string $url): string => $this->fail("Read {$url}"));

        $submitted = $this->submitEmailed(['theirs.csv'], $this->clientCompany);

        $this->assertSame('not_found', $submitted['outcome'], json_encode($submitted));
    }

    public function testAnotherCompanyCannotResolveTheSellersSalesOrder(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [['description' => 'Something we do not sell', 'quantity' => 1, 'unit_price' => 1.00], ['upc' => $black->barcode, 'quantity' => 1]],
        ]]);
        $submitted = $this->submitTool()->__invoke(po_text: 'one thing we do not sell');

        $result = new ResolveCustomerPoLineTool()
            ->withContext($this->kanvasApp, $this->clientCompany, $this->user)
            ->__invoke(sales_order_id: $submitted['sales_order_id'], line: 1, drop: true);

        $this->assertSame('not_found', $result['outcome']);
        $this->assertSame(2, SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail()->lines()->count());
    }

    public function testAnOrganizationThatIsNotAClientIsRefused(): void
    {
        $result = $this->submitTool()->__invoke(po_text: 'anything', customer_organization_id: PHP_INT_MAX);

        $this->assertFalse($result['success']);
    }

    public function testTheToolsAreForInternalAgentsOnly(): void
    {
        $this->assertInstanceOf(RequiresSystemAgent::class, new SubmitCustomerPoTool());
        $this->assertInstanceOf(RequiresSystemAgent::class, new ResolveCustomerPoLineTool());
        $this->assertInstanceOf(RequiresSystemAgent::class, new SendCustomerPoQuoteTool());
    }

    public function testACodeTwoProductsShareWaitsForAPersonAndTheirChoiceIsRemembered(): void
    {
        $set = $this->variant('4511338063217');
        $promo = $this->variant('4511338063217');
        $po = ['buyer_name' => $this->customer->name, 'lines' => [['upc' => $set->barcode, 'quantity' => 1, 'quantity_unit' => 'unit', 'unit_price' => 2.90]]];
        CustomerPoDocumentAgent::fake([$po, $po]);
        FakeErpCatalog::$items = [$set->barcode => 'ERP-1'];

        $submitted = $this->submitTool()->__invoke(po_text: 'one manga set');

        $this->assertSame(['line_1_product'], array_column($submitted['open_differences'], 'key'));
        $this->assertStringContainsString('2 products share this code', $submitted['open_differences'][0]['we_have']);
        $this->assertStringContainsString((string) $set->sku, $submitted['open_differences'][0]['we_have']);
        $this->assertStringContainsString((string) $promo->sku, $submitted['open_differences'][0]['we_have']);
        $salesOrder = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
        $this->assertNull($salesOrder->lines()->firstOrFail()->inventory_variant_id, 'Neither product is picked for them.');
        $this->assertSame([], FakeErpCatalog::$imported, 'A code the catalog has twice is not imported from the ERP as missing.');

        $byBarcode = $this->resolveTool()->__invoke(
            sales_order_id: $submitted['sales_order_id'],
            line: 1,
            product_code: (string) $set->barcode,
        );

        $this->assertFalse($byBarcode['success'], 'The shared barcode is no answer to "which one".');
        $this->assertSame(['line_1_product'], $salesOrder->fresh()->openDifferenceKeys());

        $resolved = $this->resolveTool()->__invoke(
            sales_order_id: $submitted['sales_order_id'],
            line: 1,
            product_code: (string) $set->sku,
        );

        $this->assertTrue($resolved['success'], json_encode($resolved));
        $this->assertSame([], $resolved['open_differences']);
        $this->assertSame($set->getId(), (int) $salesOrder->lines()->firstOrFail()->inventory_variant_id);

        $next = $this->submitTool()->__invoke(po_text: 'one manga set, again');

        $this->assertSame([], $next['open_differences'], 'The same client is not asked twice.');
        $nextOrder = SalesOrder::query()->whereKey($next['sales_order_id'])->firstOrFail();
        $this->assertSame($set->getId(), (int) $nextOrder->lines()->firstOrFail()->inventory_variant_id);
    }

    public function testAQuantityOffTheMinimumOrderSaysWhy(): void
    {
        $set = $this->variant('4511338052679');
        $set->addAttributes($this->user, [['name' => 'minimum_order_quantity', 'value' => 6]]);
        $this->clientPrices([$set->barcode => 2.90]);
        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [['upc' => $set->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 2.90]],
        ]]);

        $submitted = $this->submitTool()->__invoke(po_text: 'three sets');

        $this->assertSame(['line_1_quantity'], array_column($submitted['open_differences'], 'key'));
        $this->assertSame('3 units', $submitted['open_differences'][0]['customer_wrote']);
        $this->assertSame('3 each, sold in multiples of 6', $submitted['open_differences'][0]['we_have']);
    }

    public function testASenderHandedOverWithItsNameStillFindsTheClient(): void
    {
        $black = $this->variant('4511338002490');
        CustomerPoDocumentAgent::fake([[
            'lines' => [['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 2.90]],
        ]]);

        $submitted = $this->submitTool()->__invoke(
            po_text: 'three black',
            sender_email: 'The Buyer <' . $this->clientCompany->email . '>',
        );

        $this->assertTrue($submitted['success'], json_encode($submitted));
        $received = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
        $this->assertSame($this->customer->getId(), (int) $received->customer_organization_id);
        $this->assertTrue($received->signature_checklist[SalesOrderValidityService::AUTHORIZED_SIGNER]);
    }

    public function testAnOrderFromTheIntakeIsDescribedWithoutAQuote(): void
    {
        $black = $this->variant('4511338002490');
        $case = $this->variant('4511338059050', stock: 0);
        $this->clientPrices([$black->barcode => 2.90, $case->barcode => 3.86]);
        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [
                ['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 3.20],
                ['upc' => $case->barcode, 'quantity' => 2, 'quantity_unit' => 'units', 'unit_price' => 3.86],
            ],
        ]]);
        $submitted = $this->submitTool()->__invoke(po_text: 'three black markers and two empty cases');

        $found = new FindCustomerOrderTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->__invoke(order_number: $submitted['order_number']);

        $this->assertSame($submitted['sales_order_id'], $found['sales_order_id']);
        $this->assertSame($this->customer->name, $found['customer']);
        $this->assertStringContainsString('there is no quote', $found['compared_with']);
        $this->assertSame(
            ['key' => 'line_1_unit_price', 'customer_wrote' => '3.2', 'we_have' => '2.9'],
            array_intersect_key($found['differences'][0], ['key' => 1, 'customer_wrote' => 1, 'we_have' => 1]),
        );
        $this->assertArrayNotHasKey('quote_value', $found['differences'][0]);
        $this->assertStringContainsString('billed at our price', $found['next']);
        $this->assertArrayNotHasKey('stock', $found['lines'][0]);
        $this->assertSame(
            ['customer_po_line' => 2, 'stock' => 'out_of_stock', 'available' => 0.0],
            array_intersect_key($found['lines'][1], ['customer_po_line' => 1, 'stock' => 1, 'available' => 1]),
        );
    }

    public function testTheAgentChangesLinesOnThePersonsWordAndNothingOnABadCode(): void
    {
        $black = $this->variant('4511338002490');
        $blender = $this->variant('4511338002483');
        $this->clientPrices([$black->barcode => 2.90, $blender->barcode => 3.10]);
        CustomerPoDocumentAgent::fake([[
            'buyer_name' => $this->customer->name,
            'lines' => [['upc' => $black->barcode, 'quantity' => 3, 'quantity_unit' => 'units', 'unit_price' => 2.90]],
        ]]);
        $submitted = $this->submitTool()->__invoke(po_text: 'three black markers');
        $adjust = new AdjustCustomerPoLinesTool()->withContext($this->kanvasApp, $this->seller, $this->user);

        $refused = $adjust->__invoke(
            sales_order_id: $submitted['sales_order_id'],
            changes: [
                ['op' => 'update', 'line' => 1, 'quantity' => 6],
                ['op' => 'add', 'product_code' => 'NO-SUCH-SKU', 'quantity' => 1],
            ],
        );

        $this->assertFalse($refused['success'] ?? false, json_encode($refused));
        $salesOrder = SalesOrder::query()->whereKey($submitted['sales_order_id'])->firstOrFail();
        $this->assertSame(3.0, (float) $salesOrder->lines()->firstOrFail()->quantity, 'Nothing was changed.');

        $adjusted = $adjust->__invoke(
            sales_order_id: $submitted['sales_order_id'],
            changes: [
                ['op' => 'update', 'line' => 1, 'quantity' => 6],
                ['op' => 'add', 'product_code' => (string) $blender->sku, 'quantity' => 2],
            ],
            reason: 'Customer called',
        );

        $this->assertTrue($adjusted['success'], json_encode($adjusted));
        $this->assertSame(2, $adjusted['lines']);
        $this->assertEqualsWithDelta(6 * 2.90 + 2 * 3.10, $adjusted['order_total'], 0.001);

        $found = new FindCustomerOrderTool()
            ->withContext($this->kanvasApp, $this->seller, $this->user)
            ->__invoke(order_number: $submitted['order_number']);

        $this->assertSame([1, 2], array_column($found['lines'], 'customer_po_line'), 'The agent names a line by this.');
    }

    /**
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function submitEmailed(array $names, ?Companies $fileOwner = null): array
    {
        $message = Message::factory()->withCompanyId($this->seller->getId())->create();

        foreach ($names as $name) {
            $file = new Filesystem();
            $file->apps_id = $this->kanvasApp->getId();
            $file->companies_id = ($fileOwner ?? $this->seller)->getId();
            $file->users_id = $this->user->getId();
            $file->name = $name;
            $file->path = 'inbound/' . uniqid() . '/' . $name;
            $file->url = 'https://example.test/' . $file->path;
            $file->size = '1234';
            $file->file_type = 'csv';
            $file->saveOrFail();
            $message->addFile($file, $name);
        }

        return $this->submitTool()->__invoke(
            message_id: $message->getId(),
            customer_organization_id: $this->customer->getId(),
            column_map: json_encode([
                'upc' => 'UPC',
                'description' => 'Name',
                'quantity' => 'Qty',
                'unit_price' => 'Price',
                'line_total' => 'Total',
            ]),
        );
    }

    private function submitTool(): SubmitCustomerPoTool
    {
        return new SubmitCustomerPoTool()->withContext($this->kanvasApp, $this->seller, $this->user);
    }

    private function resolveTool(): ResolveCustomerPoLineTool
    {
        return new ResolveCustomerPoLineTool()->withContext($this->kanvasApp, $this->seller, $this->user);
    }
}
