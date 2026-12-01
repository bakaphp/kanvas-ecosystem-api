<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use App\GraphQL\Scribe\Mutations\Invoices\InvoiceMutation;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Scribe\Banking\Models\BankAccount;
use Kanvas\Scribe\Bills\Actions\CreateBillAction;
use Kanvas\Scribe\Bills\Actions\ReceiveBillAction;
use Kanvas\Scribe\Bills\DataTransferObject\Bill as BillData;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Scribe\ScribeTestCase;

/**
 * Recording a payment from the screen. The allocation's status and source type are enums on the model, and
 * asking for them used to fail the whole answer after the payment had already been recorded.
 */
class PaymentAllocationGraphQLTest extends ScribeTestCase
{
    private const string PAY_INVOICE = '
        mutation ($id: ID!, $input: ScribeAllocatePaymentInput!) {
            allocateScribeInvoicePayment(id: $id, input: $input) {
                status
                source_type
                amount_native
                payment { method reference payment_date }
            }
        }';

    private const string READ_INVOICE = '
        query ($id: Mixed) {
            scribeInvoices(where: { column: ID, value: $id }) {
                data {
                    document_status
                    paid_native
                    balance_due_native
                    paid_at
                    allocations { status amount_native }
                }
            }
        }';

    public function test_an_invoice_is_paid_from_the_screen_in_two_payments(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Paying Customer'), 1000.0, 180.0);

        $first = $this->graphQL(self::PAY_INVOICE, [
            'id' => $invoice->getId(),
            'input' => [
                'amount_native' => 180,
                'method' => 'WIRE',
                'reference' => 'TRX-1',
                'paid_at' => '2026-06-20 10:00:00',
            ],
        ])->assertSuccessful()->json('data.allocateScribeInvoicePayment');

        $this->assertSame('ACTIVE', $first['status']);
        $this->assertSame('PAYMENT', $first['source_type']);
        $this->assertSame(
            [
                'method' => 'WIRE',
                'reference' => 'TRX-1',
                'payment_date' => '2026-06-20',
            ],
            $first['payment']
        );

        $open = $this->readInvoice($invoice->getId());
        $this->assertSame('ISSUED', $open['document_status']);
        $this->assertEqualsWithDelta(1000.0, (float) $open['balance_due_native'], 0.001);
        $this->assertNull($open['paid_at']);

        $this->graphQL(self::PAY_INVOICE, [
            'id' => $invoice->getId(),
            'input' => ['amount_native' => (float) $open['balance_due_native']],
        ])->assertSuccessful()->assertJsonPath('data.allocateScribeInvoicePayment.payment.method', 'MANUAL');

        $paid = $this->readInvoice($invoice->getId());
        $this->assertSame('PAID', $paid['document_status']);
        $this->assertEqualsWithDelta(0.0, (float) $paid['balance_due_native'], 0.001);
        $this->assertEqualsWithDelta(1180.0, (float) $paid['paid_native'], 0.001);
        $this->assertNotNull($paid['paid_at']);
        $this->assertSame(['ACTIVE', 'ACTIVE'], array_column($paid['allocations'], 'status'));
    }

    public function test_the_status_of_a_bill_payment_can_be_read(): void
    {
        $bill = new CreateBillAction(
            BillData::fromMultiple($this->kanvasApp, $this->company, [
                'vendor_organization_id' => $this->seedTestOrganization('Paid Vendor')->getId(),
                'currency' => 'USD',
                'bill_number' => 'PAY-' . uniqid(),
                'bill_date' => Carbon::today()->toDateString(),
                'lines' => [[
                    'description' => 'Travel',
                    'quantity' => 1,
                    'unit_price_native' => 100,
                    'expense_account_id' => $this->accountIdBySubType(AccountSubTypeEnum::TRAVEL_AND_MEALS),
                ]],
            ])
        )->execute();
        $bill = new ReceiveBillAction($bill, $bill->vendor)->execute();

        $this->graphQL('
            mutation ($id: ID!, $input: ScribeAllocatePaymentInput!) {
                allocateScribeBillPayment(id: $id, input: $input) { status amount_native }
            }', ['id' => $bill->getId(), 'input' => ['amount_native' => 100]])
            ->assertSuccessful()
            ->assertJsonPath('data.allocateScribeBillPayment.status', 'ACTIVE');
    }

    public function test_a_payment_is_not_recorded_against_another_companys_bank_account(): void
    {
        $customer = $this->seedTestOrganization('Bank Account Customer');
        $invoice = $this->issueTestInvoice($customer, 100.0, 0.0);
        $foreign = $this->bankAccountOfAnotherCompany();

        $invoicePayment = $this->graphQL(self::PAY_INVOICE, [
            'id' => $invoice->getId(),
            'input' => ['amount_native' => 100, 'bank_account_id' => $foreign->getId()],
        ]);

        $prepayment = $this->graphQL('
            mutation ($input: ScribeCustomerPrepaymentInput!) {
                recordScribeCustomerPrepayment(input: $input) { id }
            }', [
            'input' => [
                'customer_organization_id' => $customer->getId(),
                'amount_native' => 50,
                'currency' => 'USD',
                'bank_account_id' => $foreign->getId(),
            ],
        ]);

        foreach ([$invoicePayment, $prepayment] as $refused) {
            $this->assertStringContainsString('BankAccount record found', (string) $refused->json('errors.0.message'));
        }

        $this->assertFalse(Payment::query()->where('bank_account_id', $foreign->getId())->exists());
        $this->assertEqualsWithDelta(100.0, (float) $invoice->refresh()->balance_due_native, 0.001);
    }

    #[DataProvider('paymentReferences')]
    public function test_an_app_key_cannot_widen_payment_input_lookups(string $field): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('App Key Payment Customer'), 100.0);
        $foreign = $field === 'bank_account_id'
            ? $this->bankAccountOfAnotherCompany()
            : $this->createFilesystemRow(companiesId: $this->company->getId() + 900000);
        $branch = app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null;
        $key = app()->bound(AppKey::class) ? app(AppKey::class) : null;
        app()->instance(AppKey::class, new AppKey());
        app()->offsetUnset(CompaniesBranches::class);

        $this->expectException(ModelNotFoundException::class);

        try {
            new InvoiceMutation()->allocatePayment(null, [
                'id' => $invoice->getId(),
                'input' => ['amount_native' => 100, $field => $foreign->getId()],
            ]);
        } finally {
            app()->forgetInstance(AppKey::class);

            if ($key !== null) {
                app()->instance(AppKey::class, $key);
            }

            if ($branch !== null) {
                app()->instance(CompaniesBranches::class, $branch);
            }
        }
    }

    public static function paymentReferences(): array
    {
        return [
            'bank account' => ['bank_account_id'],
            'proof file' => ['proof_filesystem_id'],
        ];
    }

    /**
     * With no ledger account of its own, the payment's entry would fall back to this company's cash account and
     * post cleanly, so nothing downstream would refuse it.
     */
    private function bankAccountOfAnotherCompany(): BankAccount
    {
        $account = new BankAccount();
        $account->apps_id = $this->kanvasApp->getId();
        $account->companies_id = $this->company->getId() + 900000;
        $account->account_name = 'Another Company Operating';
        $account->currency = 'USD';
        $account->gl_account_id = 0;
        $account->saveOrFail();

        return $account;
    }

    /**
     * @return array<string, mixed>
     */
    private function readInvoice(int $id): array
    {
        return $this->graphQL(self::READ_INVOICE, ['id' => $id])
            ->assertSuccessful()
            ->json('data.scribeInvoices.data.0');
    }
}
