<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use Illuminate\Support\Carbon;
use Kanvas\Scribe\Bills\Actions\CreateBillAction;
use Kanvas\Scribe\Bills\Actions\ReceiveBillAction;
use Kanvas\Scribe\Bills\DataTransferObject\Bill as BillData;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Tests\Scribe\ScribeTestCase;

class PaymentReceiptGraphQLTest extends ScribeTestCase
{
    private const string PAY_INVOICE = '
        mutation ($id: ID!, $input: ScribeAllocatePaymentInput!) {
            allocateScribeInvoicePayment(id: $id, input: $input) {
                payment {
                    id
                    files { data { id name } }
                    receipt { id }
                }
            }
        }';

    private const string ISSUE = '
        mutation ($payment_id: ID!, $input: ScribeIssuePaymentReceiptInput) {
            issueScribePaymentReceipt(payment_id: $payment_id, input: $input) {
                id
                receipt_number
                customer_name
                currency
                amount
                receiving_bank
                transfer_scope
                payer_bank
                instrument_number
                instrument_date
                received_by
                invoices { invoice_id invoice_number amount }
                payment { id receipt { id } }
                files { data { name } }
            }
        }';

    public function test_a_payment_recorded_on_screen_keeps_its_proof_and_gets_its_receipt(): void
    {
        $this->requirePdfBinary();

        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Receipt GraphQL Customer'), 1000.0);
        $proof = $this->createFilesystemRow(name: 'transfer-slip.jpg');

        $payment = $this->graphQL(self::PAY_INVOICE, [
            'id' => $invoice->getId(),
            'input' => ['amount_native' => 1000, 'method' => 'WIRE', 'proof_filesystem_id' => $proof->getId()],
        ])->assertSuccessful()->json('data.allocateScribeInvoicePayment.payment');

        $this->assertSame(['transfer-slip.jpg'], array_column($payment['files']['data'], 'name'));
        $this->assertNull($payment['receipt']);

        $receipt = $this->graphQL(self::ISSUE, [
            'payment_id' => $payment['id'],
            'input' => [
                'receiving_bank' => 'Banco BHD',
                'transfer_scope' => 'INTERNATIONAL',
                'payer_bank' => 'Test Bank',
                'instrument_number' => '4471',
                'instrument_date' => '2026-06-20',
                'received_by' => 'Test Receiver',
            ],
        ])->assertSuccessful()->json('data.issueScribePaymentReceipt');

        $this->assertSame('Receipt GraphQL Customer', $receipt['customer_name']);
        $this->assertSame('USD', $receipt['currency']);
        $this->assertEqualsWithDelta(1000.0, (float) $receipt['amount'], 0.001);
        $this->assertSame('Banco BHD', $receipt['receiving_bank']);
        $this->assertSame('INTERNATIONAL', $receipt['transfer_scope']);
        $this->assertSame('Test Receiver', $receipt['received_by']);
        $this->assertSame('Test Bank', $receipt['payer_bank']);
        $this->assertSame('4471', $receipt['instrument_number']);
        $this->assertSame('2026-06-20', $receipt['instrument_date']);
        $this->assertSame(
            [['invoice_id' => (string) $invoice->getId(), 'invoice_number' => $invoice->invoice_number]],
            array_map(
                fn (array $row): array => array_intersect_key($row, ['invoice_id' => 1, 'invoice_number' => 1]),
                $receipt['invoices']
            )
        );
        $this->assertSame($receipt['id'], $receipt['payment']['receipt']['id']);
        $this->assertStringStartsWith('recibo-de-pago-', $receipt['files']['data'][0]['name']);

        $again = $this->graphQL(self::ISSUE, ['payment_id' => $payment['id']])
            ->assertSuccessful()
            ->json('data.issueScribePaymentReceipt');

        $this->assertSame($receipt['id'], $again['id']);
        $this->assertSame($receipt['receipt_number'], $again['receipt_number']);
        $this->assertCount(1, $again['files']['data'], 'Asking again must not render a second PDF.');
    }

    public function test_receipts_are_listed_and_filtered_by_the_day_they_were_issued(): void
    {
        $this->requirePdfBinary();

        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Listed Receipt Customer'), 250.0);
        $paymentId = $this->graphQL(self::PAY_INVOICE, ['id' => $invoice->getId(), 'input' => ['amount_native' => 250]])
            ->json('data.allocateScribeInvoicePayment.payment.id');
        $receiptId = $this->graphQL(
            self::ISSUE,
            ['payment_id' => $paymentId, 'input' => ['receiving_bank' => 'Banco BHD', 'transfer_scope' => 'NATIONAL']]
        )->json('data.issueScribePaymentReceipt.id');

        $list = fn (string $from, string $to): array => $this->graphQL('
            query ($payment: Mixed, $from: Mixed, $to: Mixed) {
                scribePaymentReceipts(where: { AND: [
                    { column: PAYMENT_ID, value: $payment }
                    { column: ISSUED_AT, operator: GTE, value: $from }
                    { column: ISSUED_AT, operator: LT, value: $to }
                ] }) { data { id receipt_number } }
            }', ['payment' => $paymentId, 'from' => $from, 'to' => $to])
            ->assertSuccessful()
            ->json('data.scribePaymentReceipts.data');

        $today = Carbon::today();
        $this->assertSame(
            [$receiptId],
            array_column($list($today->toDateString(), $today->copy()->addDay()->toDateString()), 'id')
        );
        $this->assertSame([], $list($today->copy()->subDays(10)->toDateString(), $today->toDateString()));
    }

    public function test_a_payment_we_made_gets_no_receipt(): void
    {
        $bill = $this->receivedBill(80.0);

        $this->graphQL('
            mutation ($id: ID!, $input: ScribeAllocatePaymentInput!) {
                allocateScribeBillPayment(id: $id, input: $input) { status }
            }', ['id' => $bill->getId(), 'input' => ['amount_native' => 80]])->assertSuccessful();

        $payment = Payment::query()
            ->where('companies_id', $this->company->getId())
            ->where('direction', PaymentDirectionEnum::OUTBOUND->value)
            ->latest('id')
            ->firstOrFail();

        $this->graphQL(self::ISSUE, ['payment_id' => $payment->getId()])
            ->assertGraphQLErrorMessage(
                'A receipt is issued for money received from a customer, not for a payment we made.'
            );
    }

    public function test_a_payment_of_another_company_is_not_found(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Foreign Receipt Customer'), 60.0);
        $paymentId = $this->graphQL(self::PAY_INVOICE, ['id' => $invoice->getId(), 'input' => ['amount_native' => 60]])
            ->json('data.allocateScribeInvoicePayment.payment.id');
        Payment::query()->whereKey($paymentId)->update(['companies_id' => $this->company->getId() + 1_000_000]);

        $response = $this->graphQL(self::ISSUE, ['payment_id' => $paymentId]);

        $this->assertNotEmpty($response->json('errors'));
        $this->assertNull($response->json('data.issueScribePaymentReceipt'));
    }

    public function test_a_bill_payment_recorded_on_screen_keeps_its_proof(): void
    {
        $bill = $this->receivedBill(120.0);
        $proof = $this->createFilesystemRow(name: 'card-receipt.pdf');

        $this->graphQL('
            mutation ($id: ID!, $input: ScribeAllocatePaymentInput!) {
                allocateScribeBillPayment(id: $id, input: $input) { payment { files { data { name } } } }
            }', ['id' => $bill->getId(), 'input' => ['amount_native' => 120, 'proof_filesystem_id' => $proof->getId()]])
            ->assertSuccessful()
            ->assertJsonPath('data.allocateScribeBillPayment.payment.files.data.0.name', 'card-receipt.pdf');

        $this->assertNotNull($bill->allocations()->firstOrFail()->payment->getFileByName(Payment::PROOF_FILE));
    }

    public function test_a_proof_from_another_company_is_refused(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Foreign Proof Customer'), 40.0);
        $foreign = $this->createFilesystemRow(companiesId: $this->company->getId() + 1_000_000);

        $response = $this->graphQL(self::PAY_INVOICE, [
            'id' => $invoice->getId(),
            'input' => ['amount_native' => 40, 'proof_filesystem_id' => $foreign->getId()],
        ]);

        $this->assertNotEmpty($response->json('errors'));
        $this->assertEqualsWithDelta(40.0, (float) $invoice->refresh()->balance_due_native, 0.001);
    }

    private function receivedBill(float $amount): Bill
    {
        $bill = new CreateBillAction(
            BillData::fromMultiple($this->kanvasApp, $this->company, [
                'vendor_organization_id' => $this->seedTestOrganization('Receipt Test Vendor')->getId(),
                'currency' => 'USD',
                'bill_number' => 'RCPT-' . uniqid(),
                'bill_date' => Carbon::today()->toDateString(),
                'lines' => [[
                    'description' => 'Travel',
                    'quantity' => 1,
                    'unit_price_native' => $amount,
                    'expense_account_id' => $this->accountIdBySubType(AccountSubTypeEnum::TRAVEL_AND_MEALS),
                ]],
            ])
        )->execute();

        return new ReceiveBillAction($bill, $bill->vendor)->execute();
    }
}
