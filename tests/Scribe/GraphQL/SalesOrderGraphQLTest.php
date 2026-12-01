<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use Illuminate\Support\Facades\DB;
use Kanvas\Enums\AppEnums;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\CreatesTestSalesOrder;

class SalesOrderGraphQLTest extends ScribeTestCase
{
    use CreatesTestSalesOrder;

    private const string REGISTER = '
        mutation ($input: ScribeCustomerPoInput!) {
            registerScribeCustomerPo(input: $input) {
                id order_number document_status po_source currency order_total customer_po_number
                customer { id }
                lines { line_number description quantity unit_price line_total }
            }
        }';

    public function test_an_order_goes_through_both_gates_through_the_api(): void
    {
        $customer = $this->seedTestOrganization('Graph Customer');
        $quote = $this->createTestQuote($customer);

        $registered = $this->graphQL(self::REGISTER, ['input' => [
            'customer_id' => $customer->getId(),
            'po_source' => 'CUSTOMER_PO',
            'quote_id' => $quote->getId(),
            'customer_po_number' => 'PO-7001',
            'customer_po_date' => '2026-11-20',
            'currency' => 'usd',
            'incoterm' => 'FOB',
            'signature_checklist' => ['authorized_signer' => true],
            'lines' => [
                ['description' => 'Pallet of rice', 'quantity' => 10, 'unit_price' => 20, 'sku' => 'RICE-1'],
                ['description' => 'Pallet of beans', 'quantity' => 5, 'unit_price' => 30, 'sku' => 'BEAN-1'],
            ],
        ]])->assertSuccessful()->json('data.registerScribeCustomerPo');

        $this->assertSame('RECEIVED', $registered['document_status']);
        $this->assertSame('CUSTOMER_PO', $registered['po_source']);
        $this->assertStringStartsWith('SO-', $registered['order_number']);
        $this->assertSame((string) $customer->getId(), $registered['customer']['id']);

        $id = $registered['id'];

        $this->graphQL('
            mutation ($id: ID!) {
                reviewScribeSalesOrder(id: $id, agreement: { incoterm: "CIF" }) {
                    differences { key po_value quote_value resolution }
                }
            }', ['id' => $id])
            ->assertJsonPath('data.reviewScribeSalesOrder.differences.0.key', 'incoterm');

        $this->graphQL('
            mutation ($id: ID!) {
                confirmScribeSalesOrder(id: $id, feasibility_confirmed: true) { id }
            }', ['id' => $id])
            ->assertGraphQLErrorMessage('Clarify every difference in writing before confirming. Still open: incoterm.');

        $this->graphQL('
            mutation ($id: ID!) {
                resolveScribeSalesOrderDifference(id: $id, key: "incoterm", resolution: "Agreed to FOB by email") {
                    differences { resolution }
                }
            }', ['id' => $id])
            ->assertJsonPath('data.resolveScribeSalesOrderDifference.differences.0.resolution', 'Agreed to FOB by email');

        $this->graphQL('
            mutation ($id: ID!) {
                confirmScribeSalesOrder(id: $id, feasibility_confirmed: true) { document_status confirmed_at }
            }', ['id' => $id])
            ->assertJsonPath('data.confirmScribeSalesOrder.document_status', 'CONFIRMED');

        $this->graphQL('
            mutation ($id: ID!) {
                acceptScribeSalesOrder(id: $id, etd: "2026-12-10", eta: "2026-12-28") { document_status etd eta }
            }', ['id' => $id])
            ->assertJsonPath('data.acceptScribeSalesOrder.document_status', 'ACCEPTED')
            ->assertJsonPath('data.acceptScribeSalesOrder.eta', '2026-12-28');

        $this->graphQL('
            query {
                scribeSalesOrders(where: { column: DOCUMENT_STATUS, value: "accepted" }) { data { id } }
            }')
            ->assertSuccessful()
            ->assertJsonFragment(['id' => $id]);

        $this->graphQL('
            query {
                scribeSalesOrders(
                    where: { column: ACCEPTED_AT, operator: GTE, value: "2000-01-01 00:00:00" }
                    orderBy: [{ column: ETD, order: DESC }]
                ) { data { id } }
            }')
            ->assertSuccessful()
            ->assertJsonFragment(['id' => $id]);
    }

    public function test_pos_from_the_intake_are_listed_by_how_they_came_in_and_what_is_left_to_settle(): void
    {
        $customer = $this->seedTestOrganization('Intake Customer');
        $byHand = $this->createReviewedSalesOrder($customer);
        $fromEmail = $this->createReviewedSalesOrder($customer);
        $fromEmail->intake_source = 'email';
        $fromEmail->review = [
            'source' => CustomerPoReviewService::SOURCE,
            'agreement' => [],
            'differences' => [
                ['key' => 'line_1_unit_price', 'field' => 'Line 1 unit price', 'po_value' => '3.2', 'quote_value' => '2.9', 'resolution' => null],
                ['key' => 'line_2_product', 'field' => 'Line 2 product', 'po_value' => 'X', 'quote_value' => null, 'resolution' => 'Dropped'],
            ],
        ];
        $fromEmail->saveOrFail();
        $fromEmail->set(ReceiveCustomerPoAction::INTAKE_FIELD, [
            'sender_email' => 'buyer@client.test',
            'format' => 'xlsx',
            'po_number_from_system' => true,
        ]);

        $listed = $this->graphQL('
            query {
                scribeSalesOrders(
                    where: { AND: [
                        { column: INTAKE_SOURCE, operator: IS_NOT_NULL }
                        { column: OPEN_DIFFERENCES_COUNT, operator: GT, value: 0 }
                    ] }
                    orderBy: [{ column: OPEN_DIFFERENCES_COUNT, order: DESC }]
                ) {
                    data {
                        id intake_source open_differences_count
                        intake { source sender_email format po_number_from_system warnings }
                        order { id }
                        lines { variant { id } match }
                        files { data { id } }
                    }
                }
            }')->assertSuccessful()->json('data.scribeSalesOrders.data');

        $ids = array_column($listed, 'id');
        $this->assertContains((string) $fromEmail->getId(), $ids);
        $this->assertNotContains((string) $byHand->getId(), $ids, 'An order registered by hand did not come through the intake.');

        $row = $listed[array_search((string) $fromEmail->getId(), $ids, true)];
        $this->assertSame(1, $row['open_differences_count'], 'A settled difference is not counted.');
        $this->assertSame(
            ['source' => 'email', 'sender_email' => 'buyer@client.test', 'format' => 'xlsx', 'po_number_from_system' => true, 'warnings' => []],
            $row['intake'],
        );
        $this->assertNull($row['order'], 'The client order only exists once the PO is confirmed.');
    }

    public function test_the_stage_totals_keep_each_currency_apart_and_never_leave_the_company(): void
    {
        $template = $this->createReviewedSalesOrder($this->seedTestOrganization('Stage Customer'));
        $place = function (array $values) use ($template): SalesOrder {
            $order = $template->replicate(['uuid']);
            $order->forceFill([
                'order_number' => 'SO-T-' . uniqid(),
                'customer_po_number' => 'PO-' . uniqid(),
                ...$values,
            ])->saveOrFail();

            return $order;
        };

        // XTS and XXX are the ISO codes for testing and "no currency": no other test's order carries them.
        $place(['currency' => 'XTS', 'order_total' => '100.5000', 'intake_source' => 'email']);
        $place(['currency' => 'XTS', 'order_total' => '50.2500']);
        $place(['currency' => 'XXX', 'order_total' => '10.0000']);
        $place([
            'currency' => 'XTS',
            'order_total' => '7.0000',
            'document_status' => SalesOrderStatusEnum::CONFIRMED,
        ]);
        $place(['currency' => 'XTS', 'order_total' => '999.0000', 'companies_id' => $this->company->getId() + 1]);

        $query = '
            query ($intake: Boolean) {
                scribeSalesOrderStages(intake_only: $intake) { document_status currency count total }
            }';
        $ours = fn (array $stages): array => array_values(array_map(
            static fn (array $stage): array => [...$stage, 'total' => (float) $stage['total']],
            array_filter(
                $stages,
                static fn (array $stage): bool => in_array($stage['currency'], ['XTS', 'XXX'], true)
            )
        ));
        $expected = [
            ['document_status' => 'RECEIVED', 'currency' => 'XTS', 'count' => 2, 'total' => 150.75],
            ['document_status' => 'RECEIVED', 'currency' => 'XXX', 'count' => 1, 'total' => 10.0],
            ['document_status' => 'CONFIRMED', 'currency' => 'XTS', 'count' => 1, 'total' => 7.0],
        ];

        $this->assertSame(
            $expected,
            $ours($this->graphQL($query)->assertSuccessful()->json('data.scribeSalesOrderStages')),
        );
        $this->assertSame(
            [['document_status' => 'RECEIVED', 'currency' => 'XTS', 'count' => 1, 'total' => 100.5]],
            $ours($this->graphQL($query, ['intake' => true])->json('data.scribeSalesOrderStages')),
        );

        // Under an app key the caller is the key's owner, in whatever company that is: ours or none of these.
        $appKey = [
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $this->kanvasApp->keys()->first()->client_secret_id,
        ];
        $underAppKey = $ours(
            $this->graphQL($query, headers: $appKey)->assertSuccessful()->json('data.scribeSalesOrderStages')
        );
        $this->assertContains(
            $underAppKey,
            [$expected, []],
            'An app key never widens a total to the other companies of the app.'
        );
    }

    public function test_a_list_row_shows_its_first_lines_and_how_many_there_are_in_one_query_each(): void
    {
        $customer = $this->seedTestOrganization('Row Summary Customer');

        foreach ([1, 2] as $ignored) {
            $order = $this->createReviewedSalesOrder($customer);

            foreach ([4, 3] as $number) {
                $order->lines()->create([
                    'line_number' => $number,
                    'description' => "Line {$number}",
                    'quantity' => 1,
                    'unit_price' => 1,
                    'line_total' => 1,
                ]);
            }
        }

        DB::connection('accounting')->enableQueryLog();

        $rows = $this->graphQL('
            query ($customer: Mixed) {
                scribeSalesOrders(where: { column: CUSTOMER_ORGANIZATION_ID, value: $customer }) {
                    data { lines_count first_lines { line_number } }
                }
            }', ['customer' => $customer->getId()])->assertSuccessful()->json('data.scribeSalesOrders.data');

        $lineQueries = array_filter(
            DB::connection('accounting')->getQueryLog(),
            static fn (array $query): bool => str_contains($query['query'], 'sales_order_lines')
        );
        DB::connection('accounting')->disableQueryLog();

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertSame(4, $row['lines_count']);
            $this->assertSame([1, 2, 3], array_column($row['first_lines'], 'line_number'), 'Three of each order.');
        }

        $this->assertCount(2, $lineQueries, 'One count and one read of the first lines for the whole page.');
    }

    public function test_operations_can_return_a_confirmed_order_with_a_reason(): void
    {
        $customer = $this->seedTestOrganization('Returned Customer');
        $quote = $this->createTestQuote($customer);
        $id = $this->graphQL(self::REGISTER, ['input' => [
            'customer_id' => $customer->getId(),
            'po_source' => 'CUSTOMER_PO',
            'quote_id' => $quote->getId(),
            'customer_po_number' => 'PO-7002',
            'customer_po_date' => '2026-11-20',
            'currency' => 'USD',
            'signature_checklist' => ['authorized_signer' => true],
            'lines' => [
                ['description' => 'Pallet of rice', 'quantity' => 10, 'unit_price' => 20, 'sku' => 'RICE-1'],
                ['description' => 'Pallet of beans', 'quantity' => 5, 'unit_price' => 30, 'sku' => 'BEAN-1'],
            ],
        ]])->json('data.registerScribeCustomerPo.id');

        $this->graphQL('mutation ($id: ID!) { reviewScribeSalesOrder(id: $id) { id } }', ['id' => $id])
            ->assertSuccessful();
        $this->graphQL('mutation ($id: ID!) { confirmScribeSalesOrder(id: $id, feasibility_confirmed: true) { id } }', ['id' => $id])
            ->assertSuccessful();

        $this->graphQL('
            mutation ($id: ID!) {
                returnScribeSalesOrder(id: $id, reason: "No container space") { document_status return_reason }
            }', ['id' => $id])
            ->assertJsonPath('data.returnScribeSalesOrder.document_status', 'RETURNED')
            ->assertJsonPath('data.returnScribeSalesOrder.return_reason', 'No container space');

        $this->graphQL('
            mutation ($id: ID!) {
                cancelScribeSalesOrder(id: $id, reason: "Customer withdrew") { document_status cancel_reason }
            }', ['id' => $id])
            ->assertJsonPath('data.cancelScribeSalesOrder.document_status', 'CANCELLED');
    }

    public function test_an_accepted_order_ships_is_delivered_and_waits_for_its_payment_through_the_api(): void
    {
        $customer = $this->seedTestOrganization('Shipping Graph Customer');
        $order = $this->createAcceptedSalesOrder($customer);
        $invoice = $this->issueInvoiceWithLines($customer, [
            ['quantity' => 10, 'unit_price' => 20],
            ['quantity' => 5, 'unit_price' => 30],
        ]);
        $id = (string) $order->getId();

        $this->graphQL('
            mutation ($id: ID!, $invoice: ID!) {
                checkScribeShippingDocuments(
                    id: $id
                    invoice_id: $invoice
                    packing_list: [{ quantity: 10 }, { quantity: 5 }]
                    bl_draft: { total_quantity: 15 }
                ) {
                    documents_checked_at
                    documents_differences { key }
                    invoice { id }
                }
            }', ['id' => $id, 'invoice' => (string) $invoice->getId()])
            ->assertJsonPath('data.checkScribeShippingDocuments.documents_differences', [])
            ->assertJsonPath('data.checkScribeShippingDocuments.invoice.id', (string) $invoice->getId());

        $this->graphQL('
            mutation ($id: ID!) {
                recordScribeShipment(
                    id: $id
                    bl_number: "BL-9001"
                    bl_date: "2026-12-10"
                    vessel: "Test Vessel"
                    containers: ["CONT-1"]
                    eta: "2026-12-28"
                ) { bl_number due_date documents_package_due_on }
            }', ['id' => $id])
            ->assertJsonPath('data.recordScribeShipment.due_date', '2027-01-29')
            ->assertJsonPath('data.recordScribeShipment.documents_package_due_on', '2026-12-15');

        $this->graphQL('
            mutation ($id: ID!) {
                markScribeDocumentsPackageSent(id: $id) { documents_package_sent_at }
            }', ['id' => $id])
            ->assertSuccessful();

        $this->graphQL('
            query {
                scribeSalesOrders(where: { column: DOCUMENT_STATUS, value: "shipped" }) {
                    data { id shipment { bl_number } collection_plan { day date } }
                }
            }')
            ->assertJsonFragment(['bl_number' => 'BL-9001'])
            ->assertJsonFragment(['day' => 50, 'date' => '2027-01-29']);

        $this->graphQL('
            mutation ($id: ID!) {
                confirmScribeDelivery(id: $id, delivered_on: "2026-12-28", pod_reference: "POD-9001") {
                    pod_reference
                    damage_reported
                }
            }', ['id' => $id])
            ->assertJsonPath('data.confirmScribeDelivery.pod_reference', 'POD-9001')
            ->assertJsonPath('data.confirmScribeDelivery.damage_reported', false);

        $this->graphQL('mutation ($id: ID!) { closeScribeSalesOrder(id: $id) { id } }', ['id' => $id])
            ->assertGraphQLErrorMessage("Sales order {$order->order_number} cannot be closed until its invoice is paid.");
    }
}
