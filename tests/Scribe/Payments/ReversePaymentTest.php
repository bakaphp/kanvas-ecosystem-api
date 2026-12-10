<?php

declare(strict_types=1);

namespace Tests\Scribe\Payments;

use Illuminate\Database\Eloquent\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Bills\Actions\AllocateBillPaymentAction;
use Kanvas\Scribe\Bills\Actions\CreateBillAction;
use Kanvas\Scribe\Bills\Actions\ReceiveBillAction;
use Kanvas\Scribe\Bills\DataTransferObject\Bill as BillData;
use Kanvas\Scribe\Bills\Enums\BillDocumentStatusEnum;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Invoices\Actions\AllocateInvoicePaymentAction;
use Kanvas\Scribe\Invoices\Enums\AllocationStatusEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Enums\ReversalReasonCodeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Enums\JournalEntryStatusEnum;
use Kanvas\Scribe\Ledger\Models\JournalEntry;
use Kanvas\Scribe\PaymentReceipts\Actions\CreatePaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\DataTransferObject\PaymentReceipt as PaymentReceiptData;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use Kanvas\Scribe\Payments\Actions\ApplyCustomerCreditAction;
use Kanvas\Scribe\Payments\Actions\CreateScribePaymentAction;
use Kanvas\Scribe\Payments\Actions\RecordCustomerPrepaymentAction;
use Kanvas\Scribe\Payments\Actions\RefundCustomerCreditAction;
use Kanvas\Scribe\Payments\Actions\ReversePaymentAction;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Tests\Scribe\ScribeTestCase;

final class ReversePaymentTest extends ScribeTestCase
{
    private const string REVERSE = '
        mutation ($id: ID!, $reason: String!, $reason_code: ScribePaymentReversalReason) {
            reverseScribePayment(id: $id, reason: $reason, reason_code: $reason_code) {
                id
                status
                reversed_at
                reversal_reason
                reversed_by { id }
            }
        }';

    public function test_a_reversed_payment_gives_the_invoice_its_balance_back_and_mirrors_its_entry(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Bounced Cheque Customer'), 1000.0, 180.0);
        $payment = $this->payInvoice($invoice, 1180.0);
        $this->assertSame(InvoiceDocumentStatusEnum::PAID, $invoice->refresh()->document_status);

        $reversed = $this->reverse($payment, 'Cheque 4471 bounced', ReversalReasonCodeEnum::BOUNCE);

        $this->assertSame(PaymentStatusEnum::REVERSED, $reversed->status);
        $this->assertSame('Cheque 4471 bounced', $reversed->reversal_reason);
        $this->assertNotNull($reversed->reversed_at);
        $this->assertSame(static::$cachedUser->getId(), (int) $reversed->reversed_by_users_id);

        $invoice->refresh();
        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->document_status);
        $this->assertEqualsWithDelta(1180.0, (float) $invoice->balance_due_native, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->paid_native, 0.001);
        $this->assertNull($invoice->paid_at);

        $allocation = $invoice->allocations()->sole();
        $this->assertSame(AllocationStatusEnum::REVERSED, $allocation->status);
        $this->assertSame(ReversalReasonCodeEnum::BOUNCE, $allocation->reversal_reason_code);
        $this->assertSame('Cheque 4471 bounced', $allocation->reversal_reason);

        $original = $this->paymentEntries($payment, 'payment')->whereNull('is_reversal_of')->sole();
        $mirror = $this->paymentEntries($payment, 'payment')->where('is_reversal_of', $original->id)->sole();
        $this->assertSame(JournalEntryStatusEnum::REVERSED, $original->status);
        $this->assertEqualsWithDelta(1180.0, (float) $mirror->lines->sum('debit_base'), 0.001);
        $this->assertEqualsWithDelta(1180.0, (float) $mirror->lines->sum('credit_base'), 0.001);
        $this->assertEqualsWithDelta(
            1180.0,
            (float) $mirror->lines
                ->where('account_id', $this->accountIdBySubType(AccountSubTypeEnum::ACCOUNTS_RECEIVABLE))
                ->sum('debit_base'),
            0.001,
            'The mirror puts the receivable back.'
        );
    }

    public function test_a_payment_spread_over_two_invoices_reopens_both(): void
    {
        $customer = $this->seedTestOrganization('Two Invoice Customer');
        $first = $this->issueTestInvoice($customer, 1000.0);
        $second = $this->issueTestInvoice($customer, 500.0);
        $payment = $this->newPayment(1500.0, PaymentDirectionEnum::INBOUND);
        $this->payInvoice($first, 1000.0, $payment);
        $this->payInvoice($second, 500.0, $payment);

        $this->reverse($payment, 'Applied to the wrong customer');

        foreach ([$first, $second] as $invoice) {
            $invoice->refresh();
            $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->document_status);
            $this->assertEqualsWithDelta((float) $invoice->total_native, (float) $invoice->balance_due_native, 0.001);
        }

        $entries = $this->paymentEntries($payment, 'payment');
        $this->assertCount(2, $entries->whereNull('is_reversal_of'));
        $this->assertCount(2, $entries->whereNotNull('is_reversal_of'), 'One mirror per entry the payment posted.');
    }

    public function test_reversing_one_of_two_payments_leaves_the_other_on_the_invoice(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Partial Payment Customer'), 1000.0);
        $bounced = $this->payInvoice($invoice, 400.0);
        $kept = $this->payInvoice($invoice, 600.0);
        $this->assertSame(InvoiceDocumentStatusEnum::PAID, $invoice->refresh()->document_status);

        $this->reverse($bounced, 'Chargeback');

        $invoice->refresh();
        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->document_status);
        $this->assertEqualsWithDelta(600.0, (float) $invoice->paid_native, 0.001);
        $this->assertEqualsWithDelta(400.0, (float) $invoice->balance_due_native, 0.001);
        $this->assertSame(PaymentStatusEnum::CLEARED, $kept->refresh()->status);
        $this->assertSame(
            [$bounced->getId() => 'reversed', $kept->getId() => 'active'],
            $invoice->allocations()->get()->mapWithKeys(
                fn ($allocation): array => [$allocation->payment_id => $allocation->status->value]
            )->all()
        );
    }

    public function test_the_receipt_of_a_reversed_payment_is_voided_and_no_new_one_is_issued(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Voided Receipt Customer'), 300.0);
        $payment = $this->payInvoice($invoice, 300.0);
        $receipt = $this->issueReceipt($payment);

        $this->reverse($payment, 'Transfer returned by the bank');

        $receipt->refresh();
        $this->assertTrue($receipt->isVoided());
        $this->assertSame('Transfer returned by the bank', $receipt->void_reason);
        $this->assertSame(static::$cachedUser->getId(), (int) $receipt->voided_by_users_id);
        $this->assertFalse((bool) $receipt->is_deleted, 'A void receipt stays on file with its number.');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is reversed');

        $this->issueReceipt($payment->refresh());
    }

    public function test_a_payment_is_reversed_only_once(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Twice Reversed Customer'), 200.0);
        $payment = $this->payInvoice($invoice, 200.0);
        $this->reverse($payment, 'Duplicate');

        try {
            $this->reverse($payment, 'Duplicate again');
            $this->fail('A reversed payment was reversed a second time.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already reversed', $e->getMessage());
        }

        $this->assertCount(
            1,
            $this->paymentEntries($payment, 'payment')->whereNotNull('is_reversal_of'),
            'The second attempt posts nothing.'
        );
    }

    public function test_a_reason_is_required(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('No Reason Customer'), 90.0);
        $payment = $this->payInvoice($invoice, 90.0);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Say why');

        $this->reverse($payment, '   ');
    }

    public function test_reversing_a_bill_payment_reopens_the_bill(): void
    {
        $bill = $this->receivedBill(250.0);
        $allocation = new AllocateBillPaymentAction(
            bill: $bill,
            amountNative: 250.0,
            method: PaymentMethodEnum::WIRE,
            user: static::$cachedUser,
        )->execute();
        $this->assertSame(BillDocumentStatusEnum::PAID, $bill->refresh()->document_status);

        $this->reverse($allocation->payment, 'Wire sent to the wrong vendor account, returned by the bank and more');

        $bill->refresh();
        $this->assertSame(BillDocumentStatusEnum::RECEIVED, $bill->document_status);
        $this->assertEqualsWithDelta(250.0, (float) $bill->balance_due_native, 0.001);
        $this->assertNull($bill->paid_at);
        $this->assertSame(AllocationStatusEnum::REVERSED, $allocation->refresh()->status);
        $this->assertLessThanOrEqual(64, mb_strlen((string) $allocation->reversal_reason));

        $entries = $this->paymentEntries($allocation->payment, 'bill_payment');
        $this->assertCount(1, $entries->whereNotNull('is_reversal_of'));
    }

    public function test_reversing_an_overpayment_also_reopens_the_invoice_its_credit_paid(): void
    {
        $customer = $this->seedTestOrganization('Overpaying Customer');
        $first = $this->issueTestInvoice($customer, 1000.0);
        $second = $this->issueTestInvoice($customer, 200.0);
        $payment = new AllocateInvoicePaymentAction(
            invoice: $first,
            amountNative: 1200.0,
            method: PaymentMethodEnum::CHECK,
            user: static::$cachedUser,
            keepExcessAsCredit: true,
        )->execute()->payment;
        new ApplyCustomerCreditAction(
            invoice: $second,
            credit: $payment,
            amountNative: 200.0,
            user: static::$cachedUser,
        )->execute();
        $this->assertSame(InvoiceDocumentStatusEnum::PAID, $second->refresh()->document_status);

        $this->reverse($payment, 'Cheque bounced');

        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $first->refresh()->document_status);
        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $second->refresh()->document_status);
        $this->assertEqualsWithDelta(200.0, (float) $second->balance_due_native, 0.001);
        $this->assertEqualsWithDelta(0.0, $payment->refresh()->customerCreditAvailable(), 0.001);

        $entries = $this->paymentEntries($payment, 'payment');
        $this->assertSame(
            $entries->whereNull('is_reversal_of')->count(),
            $entries->whereNotNull('is_reversal_of')->count(),
            'The payment entry and the credit application each get their mirror.'
        );
    }

    public function test_a_credit_that_was_refunded_is_reversed_only_after_its_refund(): void
    {
        $customer = $this->seedTestOrganization('Refunded Credit Customer');
        $credit = new RecordCustomerPrepaymentAction(
            customer: $customer,
            amountNative: 500.0,
            currency: 'USD',
            user: static::$cachedUser,
        )->execute();
        $refund = new RefundCustomerCreditAction(
            credit: $credit,
            amountNative: 200.0,
            user: static::$cachedUser,
        )->execute();

        try {
            $this->reverse($credit->refresh(), 'Transfer returned');
            $this->fail('A credit with a refund paid out of it was reversed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('reverse that refund first', $e->getMessage());
        }

        $this->reverse($refund, 'Refund sent twice');
        $this->assertEqualsWithDelta(500.0, $credit->refresh()->customerCreditAvailable(), 0.001);

        $this->assertSame(PaymentStatusEnum::REVERSED, $this->reverse($credit, 'Transfer returned')->status);
    }

    public function test_the_screen_reverses_a_payment(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Screen Reversal Customer'), 700.0);
        $payment = $this->payInvoice($invoice, 700.0);

        $this->graphQL(self::REVERSE, [
            'id' => $payment->getId(),
            'reason' => 'Cheque bounced',
            'reason_code' => 'BOUNCE',
        ])
            ->assertSuccessful()
            ->assertJsonPath('data.reverseScribePayment.status', 'REVERSED')
            ->assertJsonPath('data.reverseScribePayment.reversal_reason', 'Cheque bounced')
            ->assertJsonPath('data.reverseScribePayment.reversed_by.id', (string) static::$cachedUser->getId());

        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->refresh()->document_status);

        $this->graphQL(self::REVERSE, ['id' => $payment->getId(), 'reason' => 'Again'])
            ->assertGraphQLErrorMessage("Payment {$payment->getId()} was already reversed on 2026-06-01.");
    }

    public function test_a_payment_of_another_company_is_not_found_from_the_screen(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Foreign Reversal Customer'), 60.0);
        $payment = $this->payInvoice($invoice, 60.0);
        Payment::query()->whereKey($payment->getId())->update(['companies_id' => $this->company->getId() + 1_000_000]);

        $response = $this->graphQL(self::REVERSE, ['id' => $payment->getId(), 'reason' => 'Not mine']);

        $this->assertNotEmpty($response->json('errors'));
        $this->assertSame(
            PaymentStatusEnum::CLEARED->value,
            Payment::query()->whereKey($payment->getId())->value('status')->value
        );
    }

    private function reverse(
        Payment $payment,
        string $reason,
        ReversalReasonCodeEnum $reasonCode = ReversalReasonCodeEnum::OTHER
    ): Payment {
        return new ReversePaymentAction(
            payment: $payment,
            reason: $reason,
            user: static::$cachedUser,
            reasonCode: $reasonCode,
        )->execute();
    }

    private function payInvoice(Invoice $invoice, float $amount, ?Payment $payment = null): Payment
    {
        return new AllocateInvoicePaymentAction(
            invoice: $invoice,
            amountNative: $amount,
            method: PaymentMethodEnum::CHECK,
            payment: $payment,
            user: static::$cachedUser,
        )->execute()->payment;
    }

    private function newPayment(float $amount, PaymentDirectionEnum $direction): Payment
    {
        return new CreateScribePaymentAction(
            app: $this->kanvasApp,
            company: $this->company,
            amountNative: $amount,
            currency: 'USD',
            direction: $direction,
            method: PaymentMethodEnum::WIRE,
            user: static::$cachedUser,
            reference: 'TEST-REF',
        )->execute();
    }

    private function issueReceipt(Payment $payment): PaymentReceipt
    {
        return new CreatePaymentReceiptAction(
            new PaymentReceiptData(
                app: $this->kanvasApp,
                company: $this->company,
                user: static::$cachedUser,
                payment: $payment,
                receivingBank: 'Banco BHD',
                transferScope: TransferScopeEnum::NATIONAL,
            )
        )->execute();
    }

    private function receivedBill(float $amount): Bill
    {
        $bill = new CreateBillAction(
            BillData::fromMultiple($this->kanvasApp, $this->company, [
                'vendor_organization_id' => $this->seedTestOrganization('Reversal Test Vendor')->getId(),
                'currency' => 'USD',
                'bill_number' => 'REV-' . uniqid(),
                'bill_date' => '2026-06-01',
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

    /**
     * @return Collection<int, JournalEntry>
     */
    private function paymentEntries(Payment $payment, string $sourceType): Collection
    {
        return JournalEntry::query()
            ->where('companies_id', $this->company->getId())
            ->where('source_type', $sourceType)
            ->where('source_id', $payment->getId())
            ->with('lines')
            ->get();
    }
}
