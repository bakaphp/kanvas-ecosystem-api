<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Tests\Scribe\ScribeTestCase;

/**
 * Smoke coverage for the PR 10 Bill GraphQL surface:
 *   - createScribeBill (mutation → CreateBillAction)
 *   - receiveScribeBill (mutation → ReceiveBillAction; requires vendor)
 *   - voidScribeBill
 *   - markScribeBillPaid
 *   - scribeBills list query with where filter
 *
 * Receive + Void require a real PayeeInterface from Guild. For this smoke test we skip the full
 * receive/void flow (no Guild factory wired here) — the Action-level Pr10BillsTest already proves
 * that path works end-to-end with a real Guild Organization. This test class verifies the GraphQL wiring:
 * resolvers reachable, errors propagate, queries paginate.
 */
class BillMutationGraphQLTest extends ScribeTestCase
{
    public function test_create_bill_mutation_writes_draft(): void
    {
        $expenseId = $this->accountIdBySubType(AccountSubTypeEnum::CLOUD_HOSTING);

        $response = $this->graphQL('
            mutation($input: ScribeBillInput!) {
                createScribeBill(input: $input) {
                    id
                    document_status
                    total_native
                    currency
                    lines {
                        id
                        description
                        expense_account { id }
                    }
                }
            }
        ', [
            'input' => [
                'currency' => 'USD',
                'fx_rate_to_base' => 1.0,
                'bill_number' => 'VENDOR-001',
                'bill_date' => '2026-06-15',
                'net_terms_days' => 30,
                'lines' => [[
                    'description' => 'Datadog Pro subscription',
                    'quantity' => 1.0,
                    'unit_price_native' => 800.0,
                    'expense_account_id' => $expenseId,
                ]],
            ],
        ])->assertSuccessful();

        $response->assertJsonPath('data.createScribeBill.document_status', 'DRAFT');
        $this->assertEquals(800.0, (float) $response->json('data.createScribeBill.total_native'));
        $this->assertSame('USD', $response->json('data.createScribeBill.currency'));
        $this->assertSame((string) $expenseId, $response->json('data.createScribeBill.lines.0.expense_account.id'));
    }

    public function test_void_draft_bill_returns_graphql_error(): void
    {
        $expenseId = $this->accountIdBySubType(AccountSubTypeEnum::CLOUD_HOSTING);

        // Create a draft, then try to void it (should fail per state machine)
        $create = $this->graphQL('
            mutation($input: ScribeBillInput!) {
                createScribeBill(input: $input) { id }
            }
        ', [
            'input' => [
                'currency' => 'USD',
                'fx_rate_to_base' => 1.0,
                'bill_number' => 'VENDOR-002',
                'lines' => [[
                    'description' => 'Line',
                    'unit_price_native' => 100.0,
                    'expense_account_id' => $expenseId,
                ]],
            ],
        ])->assertSuccessful();

        $billId = $create->json('data.createScribeBill.id');

        $voidResponse = $this->graphQL('
            mutation($id: ID!) { voidScribeBill(id: $id, void_reason_code: "mistake") { id } }
        ', ['id' => $billId]);

        $payload = $voidResponse->json();
        $this->assertArrayHasKey(
            'errors',
            $payload,
            'Voiding a draft Bill should produce a GraphQL error (no Receive JE to reverse).',
        );
    }

    public function test_mark_paid_on_zero_balance_returns_bill(): void
    {
        $expenseId = $this->accountIdBySubType(AccountSubTypeEnum::CLOUD_HOSTING);

        // Create a draft bill with $0 total — markBillPaid on zero balance is a degenerate but legal call
        $create = $this->graphQL('
            mutation($input: ScribeBillInput!) {
                createScribeBill(input: $input) { id }
            }
        ', [
            'input' => [
                'currency' => 'USD',
                'fx_rate_to_base' => 1.0,
                'lines' => [[
                    'description' => 'Free trial',
                    'unit_price_native' => 0.0,
                    'expense_account_id' => $expenseId,
                ]],
            ],
        ])->assertSuccessful();

        $billId = $create->json('data.createScribeBill.id');

        // Mark paid on a draft with $0 balance — should succeed (no allocations needed; the recompute lands
        // on balance_due=0 and the state-machine flip is gated by canTransition)
        $response = $this->graphQL('
            mutation($id: ID!) { markScribeBillPaid(id: $id) { id document_status } }
        ', ['id' => $billId])->assertSuccessful();

        // Draft → Paid isn't allowed by the state machine; markBillPaid stays a no-op on drafts.
        $response->assertJsonPath('data.markScribeBillPaid.document_status', 'DRAFT');
    }

    public function test_scribe_bills_list_query_filters_by_status(): void
    {
        $expenseId = $this->accountIdBySubType(AccountSubTypeEnum::CLOUD_HOSTING);

        // Seed one draft
        $this->graphQL('
            mutation($input: ScribeBillInput!) {
                createScribeBill(input: $input) { id }
            }
        ', [
            'input' => [
                'currency' => 'USD',
                'fx_rate_to_base' => 1.0,
                'lines' => [[
                    'description' => 'Line',
                    'unit_price_native' => 50.0,
                    'expense_account_id' => $expenseId,
                ]],
            ],
        ])->assertSuccessful();

        $response = $this->graphQL('
            query {
                scribeBills(
                    first: 25
                    where: { column: DOCUMENT_STATUS, operator: EQ, value: "draft" }
                ) {
                    data { id document_status }
                    paginatorInfo { total }
                }
            }
        ')->assertSuccessful();

        $this->assertGreaterThanOrEqual(
            1,
            (int) $response->json('data.scribeBills.paginatorInfo.total'),
            'At least the bill we just created should appear in the draft filter.',
        );

        foreach ($response->json('data.scribeBills.data') as $row) {
            $this->assertSame('DRAFT', $row['document_status']);
        }
    }

    public function test_receive_without_vendor_returns_graphql_error(): void
    {
        $expenseId = $this->accountIdBySubType(AccountSubTypeEnum::CLOUD_HOSTING);

        $create = $this->graphQL('
            mutation($input: ScribeBillInput!) {
                createScribeBill(input: $input) { id }
            }
        ', [
            'input' => [
                'currency' => 'USD',
                'fx_rate_to_base' => 1.0,
                'lines' => [[
                    'description' => 'Line',
                    'unit_price_native' => 100.0,
                    'expense_account_id' => $expenseId,
                ]],
            ],
        ])->assertSuccessful();

        $billId = $create->json('data.createScribeBill.id');
        $this->assertSame(
            0,
            (int) (Bill::query()->where('id', $billId)->value('vendor_organization_id') ?? 0),
            'Smoke: bill has no vendor pre-receive.',
        );

        $response = $this->graphQL('
            mutation($id: ID!) { receiveScribeBill(id: $id) { id } }
        ', ['id' => $billId]);

        $payload = $response->json();
        $this->assertArrayHasKey(
            'errors',
            $payload,
            'Receiving a bill with no vendor reference should error.',
        );
    }

    public function test_a_bill_goes_from_draft_to_paid_through_the_screen(): void
    {
        $bill = $this->graphQL('
            mutation($input: ScribeBillInput!) { createScribeBill(input: $input) { id document_status } }
        ', [
            'input' => [
                'vendor_organization_id' => $this->seedTestOrganization('Screen Vendor')->getId(),
                'currency' => 'USD',
                'bill_number' => 'SCREEN-' . uniqid(),
                'bill_date' => $this->fiscalPeriodStart(),
                'lines' => [[
                    'description' => 'Hosting',
                    'unit_price_native' => 500.0,
                    'expense_account_id' => $this->accountIdBySubType(AccountSubTypeEnum::CLOUD_HOSTING),
                ]],
            ],
        ])->assertSuccessful()->json('data.createScribeBill');

        $this->graphQL(
            'mutation($id: ID!) { submitScribeBillForApproval(id: $id) { document_status } }',
            ['id' => $bill['id']]
        )->assertSuccessful()->assertJsonPath('data.submitScribeBillForApproval.document_status', 'PENDING_APPROVAL');

        $this->graphQL('
            query { scribeBills(where: { column: DOCUMENT_STATUS, value: "pending_approval" }) { data { id } } }
        ')->assertSuccessful()->assertJsonFragment(['id' => $bill['id']]);

        $this->graphQL(
            'mutation($id: ID!) { approveScribeBill(id: $id) { document_status balance_due_native } }',
            ['id' => $bill['id']]
        )->assertSuccessful()->assertJsonPath('data.approveScribeBill.document_status', 'RECEIVED');

        $this->graphQL('
            mutation($id: ID!, $input: ScribeAllocatePaymentInput!) {
                allocateScribeBillPayment(id: $id, input: $input) { status payment { method } }
            }
        ', ['id' => $bill['id'], 'input' => ['amount_native' => 500, 'method' => 'ACH']])
            ->assertSuccessful()
            ->assertJsonPath('data.allocateScribeBillPayment.payment.method', 'ACH');

        $this->assertSame('paid', Bill::getById((int) $bill['id'])->document_status->value);
    }
}
