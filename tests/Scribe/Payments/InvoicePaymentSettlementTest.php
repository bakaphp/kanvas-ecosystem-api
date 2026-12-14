<?php

declare(strict_types=1);

namespace Tests\Scribe\Payments;

use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Kanvas\Scribe\FxRates\Models\FxRate;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\IssueInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Ledger\Models\JournalEntry;
use Kanvas\Scribe\PaymentReceipts\Actions\CreatePaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\DataTransferObject\PaymentReceipt as PaymentReceiptData;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\PaymentReceipts\Services\PaymentReceiptPdfService;
use Kanvas\Scribe\Payments\Actions\RefundCustomerCreditAction;
use Kanvas\Scribe\Payments\Actions\ReversePaymentAction;
use Kanvas\Scribe\Payments\Enums\ConfigurationEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;
use PHPUnit\Framework\Attributes\Group;
use Spatie\LaravelData\DataCollection;
use Tests\Scribe\Payments\Concerns\ResetsWriteOffLimit;
use Tests\Scribe\ScribeTestCase;

/**
 * What a customer payment can settle besides the money itself: a written-off remainder, tax the customer
 * withheld, money beyond the invoice kept as their credit, and the exchange difference of a foreign invoice.
 */
#[Group('serial')]
class InvoicePaymentSettlementTest extends ScribeTestCase
{
    use ResetsWriteOffLimit;

    private const string PAY = '
        mutation ($id: ID!, $input: ScribeAllocatePaymentInput!) {
            allocateScribeInvoicePayment(id: $id, input: $input) {
                amount_native
                payment { id amount_native customer_credit_available }
            }
        }';

    public function test_a_wire_short_by_its_bank_fee_closes_the_invoice(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Write Off Customer'), 500.0);

        $payment = $this->pay($invoice, [
            'amount_native' => 499.25,
            'write_off' => ['amount_native' => 0.75, 'reason' => 'BANK_FEES'],
        ])->assertSuccessful()->json('data.allocateScribeInvoicePayment.payment');

        $invoice->refresh();
        $this->assertSame('paid', $invoice->document_status->value);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->balance_due_native, 0.0001);
        $this->assertEqualsWithDelta(499.25, (float) $payment['amount_native'], 0.0001);
        $this->assertEquals(
            ['1000' => 499.25, '6000' => 0.75, '1100' => -500.0],
            $this->entry((int) $payment['id'])
        );
    }

    public function test_a_write_off_over_the_company_limit_is_refused_and_nothing_is_recorded(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Write Off Limit Customer'), 500.0);

        $this->pay($invoice, [
            'amount_native' => 490,
            'write_off' => ['amount_native' => 10, 'reason' => 'SMALL_BALANCE'],
        ])->assertGraphQLErrorMessage(
            'A payment may write off at most 1.00 and this one writes off 10.00. '
            . 'Use a credit note for a larger difference.'
        );

        $this->assertEqualsWithDelta(500.0, (float) $invoice->refresh()->balance_due_native, 0.0001);

        $this->company->set(ConfigurationEnum::WRITE_OFF_LIMIT->value, 25);

        $this->pay($invoice, [
            'amount_native' => 490,
            'write_off' => ['amount_native' => 10, 'reason' => 'SMALL_BALANCE'],
        ])->assertSuccessful();

        $this->assertSame('paid', $invoice->refresh()->document_status->value);
    }

    public function test_a_customer_who_withholds_tax_pays_the_net_and_the_invoice_closes_on_the_gross(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Withholding Customer'), 1000.0, 180.0);

        $payment = $this->pay($invoice, [
            'amount_native' => 1026,
            'withholdings' => [
                ['type' => 'SALES_TAX', 'amount_native' => 54],
                ['type' => 'INCOME_TAX', 'amount_native' => 100],
            ],
        ])->assertSuccessful()->json('data.allocateScribeInvoicePayment.payment');

        $invoice->refresh();
        $this->assertSame('paid', $invoice->document_status->value);
        $this->assertEqualsWithDelta(1180.0, (float) $invoice->paid_native, 0.0001);
        $this->assertEqualsWithDelta(1026.0, (float) $payment['amount_native'], 0.0001, 'The payment is the money.');
        $this->assertEquals(
            ['1000' => 1026.0, '1620' => 54.0, '1630' => 100.0, '1100' => -1180.0],
            $this->entry((int) $payment['id'])
        );
        $this->assertEquals(
            ['payment' => 1026.0, 'withholding' => 154.0],
            $invoice->allocations()->get()
                ->groupBy(fn ($row) => $row->source_type->value)
                ->map(fn ($rows) => (float) $rows->sum('amount_native'))
                ->all()
        );
    }

    public function test_the_receipt_of_a_payment_with_withholdings_says_what_was_withheld(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Withheld Receipt Customer'), 1000.0, 180.0);
        $paymentId = (int) $this->pay($invoice, [
            'amount_native' => 1026,
            'withholdings' => [
                ['type' => 'SALES_TAX', 'amount_native' => 54],
                ['type' => 'INCOME_TAX', 'amount_native' => 100],
            ],
        ])->json('data.allocateScribeInvoicePayment.payment.id');

        $receipt = new CreatePaymentReceiptAction(
            new PaymentReceiptData(
                app: $this->kanvasApp,
                company: $this->company,
                user: static::$cachedUser,
                payment: Payment::findOrFail($paymentId),
                receivingBank: 'Banco BHD',
                transferScope: TransferScopeEnum::NATIONAL,
            )
        )->execute();

        $this->assertEqualsWithDelta(1026.0, $receipt->amount, 0.0001, 'The receipt is for the money received.');
        $this->assertEqualsWithDelta(1180.0, (float) $receipt->invoices[0]['amount'], 0.0001);
        $this->assertEqualsWithDelta(154.0, (float) $receipt->invoices[0]['withheld'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $receipt->invoices[0]['written_off'], 0.0001);
        $this->assertStringContainsString(
            'Retenciones: US$154.00',
            new PaymentReceiptPdfService($receipt)->render()
        );
    }

    public function test_withholdings_larger_than_the_balance_are_refused(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Over Withholding Customer'), 100.0);

        $response = $this->pay($invoice, [
            'amount_native' => 10,
            'withholdings' => [['type' => 'INCOME_TAX', 'amount_native' => 150]],
        ]);

        $this->assertStringContainsString('exceed the remaining balance', (string) $response->json('errors.0.message'));
        $this->assertEqualsWithDelta(100.0, (float) $invoice->refresh()->balance_due_native, 0.0001);
    }

    public function test_money_beyond_the_invoice_is_refused_unless_it_is_kept_as_the_customers_credit(): void
    {
        $customer = $this->seedTestOrganization('Overpaying Customer');
        $invoice = $this->issueTestInvoice($customer, 100.0);

        $this->assertNotEmpty($this->pay($invoice, ['amount_native' => 150])->json('errors'));
        $this->assertEqualsWithDelta(100.0, (float) $invoice->refresh()->balance_due_native, 0.0001);

        $payment = $this->pay($invoice, ['amount_native' => 150, 'keep_excess_as_credit' => true])
            ->assertSuccessful()
            ->json('data.allocateScribeInvoicePayment');

        $this->assertEqualsWithDelta(100.0, (float) $payment['amount_native'], 0.0001);
        $this->assertEqualsWithDelta(150.0, (float) $payment['payment']['amount_native'], 0.0001);
        $this->assertEqualsWithDelta(50.0, (float) $payment['payment']['customer_credit_available'], 0.0001);
        $this->assertSame('paid', $invoice->refresh()->document_status->value);
        $this->assertEquals(
            ['1000' => 150.0, '1100' => -100.0, '2400' => -50.0],
            $this->entry((int) $payment['payment']['id'])
        );
    }

    public function test_a_credit_pays_a_later_invoice_of_the_same_customer_and_the_rest_is_refunded(): void
    {
        $customer = $this->seedTestOrganization('Credit Customer');
        $creditId = (int) $this->pay(
            $this->issueTestInvoice($customer, 100.0),
            ['amount_native' => 150, 'keep_excess_as_credit' => true]
        )->json('data.allocateScribeInvoicePayment.payment.id');
        $later = $this->issueTestInvoice($customer, 30.0);
        $stranger = $this->issueTestInvoice($this->seedTestOrganization('Other Credit Customer'), 30.0);

        $this->assertSame([(string) $creditId], $this->credits($customer->getId()));

        $this->applyCredit($stranger, $creditId, 10)
            ->assertGraphQLErrorMessage(
                "Payment {$creditId} is not a credit of the customer on invoice {$stranger->getId()}."
            );

        $this->applyCredit($later, $creditId, 30)
            ->assertSuccessful()
            ->assertJsonPath('data.applyScribeCustomerCredit.source_type', 'OVERPAYMENT');

        $this->assertSame('paid', $later->refresh()->document_status->value);
        $this->assertEqualsWithDelta(20.0, Payment::findOrFail($creditId)->customerCreditAvailable(), 0.0001);

        $again = $this->issueTestInvoice($customer, 40.0);
        $tooMuch = $this->applyCredit($again, $creditId, 40);
        $this->assertStringContainsString('does not fit', (string) $tooMuch->json('errors.0.message'));

        $refund = $this->graphQL('
            mutation ($payment_id: ID!, $input: ScribeCustomerCreditRefundInput!) {
                refundScribeCustomerCredit(payment_id: $payment_id, input: $input) { id direction amount_native }
            }', ['payment_id' => $creditId, 'input' => ['amount_native' => 20, 'method' => 'WIRE']])
            ->assertSuccessful()
            ->json('data.refundScribeCustomerCredit');

        $this->assertSame('OUTBOUND', $refund['direction']);
        $this->assertEquals(['2400' => 20.0, '1000' => -20.0], $this->entry((int) $refund['id']));
        $this->assertEqualsWithDelta(0.0, Payment::findOrFail($creditId)->customerCreditAvailable(), 0.0001);
        $this->assertSame([], $this->credits($customer->getId()));

        $this->graphQL('
            mutation ($payment_id: ID!, $input: ScribeCustomerCreditRefundInput!) {
                refundScribeCustomerCredit(payment_id: $payment_id, input: $input) { id }
            }', ['payment_id' => $creditId, 'input' => ['amount_native' => 1]])
            ->assertGraphQLErrorMessage("The customer has 0.00 USD left on payment {$creditId}: 1 cannot be refunded.");
    }

    public function test_money_paid_before_the_invoice_waits_as_a_prepayment_and_then_pays_it(): void
    {
        $customer = $this->seedTestOrganization('Prepaying Customer');

        $prepayment = $this->graphQL('
            mutation ($input: ScribeCustomerPrepaymentInput!) {
                recordScribeCustomerPrepayment(input: $input) { id direction amount_native customer_credit_available }
            }', ['input' => [
                'customer_organization_id' => $customer->getId(),
                'amount_native' => 200,
                'currency' => 'USD',
                'method' => 'WIRE',
            ]])
            ->assertSuccessful()
            ->json('data.recordScribeCustomerPrepayment');

        $this->assertEqualsWithDelta(200.0, (float) $prepayment['customer_credit_available'], 0.0001);
        $this->assertEquals(['1000' => 200.0, '2300' => -200.0], $this->entry((int) $prepayment['id']));

        $invoice = $this->issueTestInvoice($customer, 200.0);

        $this->applyCredit($invoice, (int) $prepayment['id'], 200)
            ->assertSuccessful()
            ->assertJsonPath('data.applyScribeCustomerCredit.source_type', 'PREPAYMENT');

        $this->assertSame('paid', $invoice->refresh()->document_status->value);
        $this->assertEqualsWithDelta(
            0.0,
            Payment::findOrFail((int) $prepayment['id'])->customerCreditAvailable(),
            0.0001
        );
    }

    public function test_a_foreign_invoice_paid_at_another_rate_books_the_exchange_difference(): void
    {
        FxRate::query()->whereIn('base_currency', ['EUR', 'USD'])->whereIn('quote_currency', ['EUR', 'USD'])->delete();
        FxRate::create([
            'apps_id' => $this->kanvasApp->getId(),
            'base_currency' => 'EUR',
            'quote_currency' => 'USD',
            'rate' => 1.10,
            'rate_date' => '2026-06-15',
            'source' => 'test',
        ]);

        $gain = $this->euroInvoice('FX Gain Customer');
        $gainPayment = (int) $this->pay($gain, ['amount_native' => 100, 'fx_rate_to_base' => 1.20])
            ->assertSuccessful()
            ->json('data.allocateScribeInvoicePayment.payment.id');

        $this->assertSame('paid', $gain->refresh()->document_status->value);
        $this->assertEquals(['1000' => 120.0, '1100' => -110.0, '7100' => -10.0], $this->entry($gainPayment));

        $loss = $this->euroInvoice('FX Loss Customer');
        $lossPayment = (int) $this->pay($loss, ['amount_native' => 100, 'fx_rate_to_base' => 1.05])
            ->assertSuccessful()
            ->json('data.allocateScribeInvoicePayment.payment.id');

        $this->assertEquals(['1000' => 105.0, '1100' => -110.0, '8100' => 5.0], $this->entry($lossPayment));
    }

    public function test_metadata_sent_with_a_payment_cannot_make_it_a_credit(): void
    {
        $customer = $this->seedTestOrganization('Forged Credit Customer');
        $invoice = $this->issueTestInvoice($customer, 100.0);

        $payment = $this->pay($invoice, [
            'amount_native' => 100,
            'metadata' => [
                'note' => 'kept',
                'customer_credit' => [
                    'organization_id' => $customer->getId(),
                    'account_sub_type' => 'customer_overpayments',
                    'refunded_native' => -500,
                ],
                'refund_of_payment_id' => 1,
            ],
        ])->assertSuccessful()->json('data.allocateScribeInvoicePayment.payment');

        $this->assertEqualsWithDelta(0.0, (float) $payment['customer_credit_available'], 0.0001);
        $this->assertSame(['note' => 'kept'], Payment::findOrFail((int) $payment['id'])->metadata);
        $this->assertSame([], $this->credits($customer->getId()));
    }

    public function test_reversing_a_refund_never_gives_credit_back_in_another_company(): void
    {
        $customer = $this->seedTestOrganization('Foreign Refund Customer');
        $creditId = (int) $this->pay(
            $this->issueTestInvoice($customer, 100.0),
            ['amount_native' => 150, 'keep_excess_as_credit' => true]
        )->json('data.allocateScribeInvoicePayment.payment.id');
        $refund = new RefundCustomerCreditAction(
            credit: Payment::findOrFail($creditId),
            amountNative: 50,
            user: static::$cachedUser,
        )->execute();

        $ours = new CustomerCreditService();
        $this->assertEqualsWithDelta(50.0, $ours->refundedNative(Payment::findOrFail($creditId)), 0.0001);

        Payment::query()->whereKey($creditId)->update(['companies_id' => $this->company->getId() + 1_000_000]);

        new ReversePaymentAction(payment: $refund, reason: 'Refund returned', user: static::$cachedUser)->execute();

        $this->assertEqualsWithDelta(
            50.0,
            $ours->refundedNative(Payment::findOrFail($creditId)),
            0.0001,
            'A credit of another company is left alone.'
        );
    }

    public function test_an_imported_invoice_takes_no_overpayment_and_no_credit(): void
    {
        $imported = $this->importTestInvoice(100.0);
        $customer = $imported->customer;

        $kept = $this->pay($imported, ['amount_native' => 150, 'keep_excess_as_credit' => true]);
        $this->assertStringContainsString(
            'is kept in an external system',
            (string) $kept->json('errors.0.message')
        );

        $creditId = (int) $this->pay(
            $this->issueTestInvoice($customer, 100.0),
            ['amount_native' => 150, 'keep_excess_as_credit' => true]
        )->json('data.allocateScribeInvoicePayment.payment.id');

        $applied = $this->applyCredit($imported, $creditId, 50);
        $this->assertStringContainsString(
            'is kept in an external system',
            (string) $applied->json('errors.0.message')
        );
        $this->assertEqualsWithDelta(50.0, Payment::findOrFail($creditId)->customerCreditAvailable(), 0.0001);
    }

    /**
     * The queries of docs/accounting/customer-payments-frontend-implementation.md, as the screen sends them.
     */
    public function test_the_queries_the_payment_screens_send_resolve(): void
    {
        $this->requirePdfBinary();

        $customer = $this->seedTestOrganization('Screen Queries Customer');
        $invoice = $this->issueTestInvoice($customer, 1000.0, 180.0);
        $proof = $this->createFilesystemRow(name: 'slip.jpg');
        $paymentId = (int) $this->pay($invoice, [
            'amount_native' => 1126,
            'proof_filesystem_id' => $proof->getId(),
            'withholdings' => [['type' => 'SALES_TAX', 'amount_native' => 54]],
            'keep_excess_as_credit' => true,
        ])->assertSuccessful()->json('data.allocateScribeInvoicePayment.payment.id');
        $this->graphQL(
            'mutation ($id: ID!, $input: ScribeIssuePaymentReceiptInput) {
                issueScribePaymentReceipt(payment_id: $id, input: $input) { id }
            }',
            ['id' => $paymentId, 'input' => ['receiving_bank' => 'Banco BHD', 'transfer_scope' => 'NATIONAL']]
        )->assertSuccessful();

        $history = $this->graphQL('
            query InvoicePayments($id: Mixed) {
              scribeInvoices(where: { column: ID, value: $id }) {
                data {
                  id invoice_number document_status currency fx_rate_to_base
                  total_native paid_native balance_due_native paid_at
                  customer { id name }
                  allocations {
                    id status source_type amount_native allocated_at metadata
                    allocated_by { id displayname }
                    payment {
                      id status method reference payment_date amount_native currency
                      customer_credit_available
                      reversed_at reversal_reason
                      files { data { id name url } }
                      receipt { id receipt_number issued_at sent_at sent_to voided_at void_reason
                                files { data { name url } } }
                    }
                  }
                }
              }
            }', ['id' => $invoice->getId()]);

        $this->assertNull($history->json('errors'));
        $lines = $history->json('data.scribeInvoices.data.0.allocations');
        $this->assertEqualsCanonicalizing(['PAYMENT', 'WITHHOLDING'], array_column($lines, 'source_type'));
        $withholding = collect($lines)->firstWhere('source_type', 'WITHHOLDING');
        $this->assertSame('sales_tax', $withholding['metadata']['kind']);
        $this->assertSame('slip.jpg', $withholding['payment']['files']['data'][0]['name']);
        $this->assertNotNull($withholding['payment']['receipt']['receipt_number']);
        $this->assertEqualsWithDelta(0.0, (float) $withholding['payment']['customer_credit_available'], 0.0001);

        $receipts = $this->graphQL('
            query Receipts($where: QueryScribePaymentReceiptsWhereWhereConditions, $page: Int) {
              scribePaymentReceipts(
                where: $where, orderBy: [{ column: ISSUED_AT, order: DESC }], first: 25, page: $page
              ) {
                data { id receipt_number customer_name currency amount issued_at sent_at voided_at
                       payment { id method reference }
                       files { data { name url } } }
                paginatorInfo { currentPage lastPage total }
              }
            }', ['where' => ['column' => 'PAYMENT_ID', 'value' => $paymentId], 'page' => 1]);

        $this->assertNull($receipts->json('errors'));
        $this->assertSame(1, $receipts->json('data.scribePaymentReceipts.paginatorInfo.total'));

        $onAccount = $this->graphQL('
            query CustomerMoneyOnAccount($id: Int!) {
              scribeCustomerCredits(customer_organization_id: $id) {
                id payment_date amount_native currency customer_credit_available reference method
              }
            }', ['id' => $customer->getId()]);

        $this->assertNull($onAccount->json('errors'));
        $this->assertSame([], $onAccount->json('data.scribeCustomerCredits'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function pay(Invoice $invoice, array $input): TestResponse
    {
        return $this->graphQL(self::PAY, ['id' => $invoice->getId(), 'input' => $input]);
    }

    private function applyCredit(Invoice $invoice, int $paymentId, float $amount): TestResponse
    {
        return $this->graphQL('
            mutation ($invoice_id: ID!, $payment_id: ID!, $amount_native: Float!) {
                applyScribeCustomerCredit(
                    invoice_id: $invoice_id, payment_id: $payment_id, amount_native: $amount_native
                ) {
                    source_type
                    amount_native
                }
            }', ['invoice_id' => $invoice->getId(), 'payment_id' => $paymentId, 'amount_native' => $amount]);
    }

    /**
     * @return list<string>
     */
    private function credits(int $organizationId): array
    {
        return $this->graphQL('
            query ($id: Int!) { scribeCustomerCredits(customer_organization_id: $id) { id } }
        ', ['id' => $organizationId])
            ->assertSuccessful()
            ->json('data.scribeCustomerCredits.*.id');
    }

    /**
     * The newest entry of a payment as account number => base amount, debits positive and credits negative.
     *
     * @return array<string, float>
     */
    private function entry(int $paymentId): array
    {
        $entry = JournalEntry::query()
            ->where('companies_id', $this->company->getId())
            ->where('source_type', 'payment')
            ->where('source_id', $paymentId)
            ->latest('id')
            ->firstOrFail();

        $debits = 0.0;
        $credits = 0.0;
        $byAccount = [];

        foreach ($entry->lines()->with('account')->get() as $line) {
            $debits += (float) $line->debit_base;
            $credits += (float) $line->credit_base;
            $byAccount[(string) $line->account->account_number] = round(
                (float) $line->debit_base - (float) $line->credit_base,
                4
            );
        }

        $this->assertEqualsWithDelta($debits, $credits, 0.0001, 'The entry balances.');

        return $byAccount;
    }

    private function euroInvoice(string $customer): Invoice
    {
        $billable = $this->seedTestOrganization($customer);

        $draft = new CreateInvoiceAction(
            data: new InvoiceData(
                app: $this->kanvasApp,
                company: $this->company,
                billable: $billable,
                lines: new DataCollection(InvoiceLineData::class, [
                    new InvoiceLineData(description: 'Test service', quantity: 1, unit_price_native: 100.0),
                ]),
                currency: 'EUR',
                fx_rate_to_base: 1.10,
                issued_date: Carbon::parse('2026-06-15'),
                due_date: Carbon::parse('2026-07-15'),
            ),
            user: static::$cachedUser,
        )->execute();

        return new IssueInvoiceAction(invoice: $draft, billable: $billable, user: static::$cachedUser)->execute();
    }
}
