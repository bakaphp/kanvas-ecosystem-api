<?php

declare(strict_types=1);

namespace Tests\Scribe\Payments;

use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ReversePaymentTool;
use Kanvas\Scribe\Invoices\Actions\AllocateInvoicePaymentAction;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Enums\ReversalReasonCodeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\AssertsToolRunKeys;

final class ReversePaymentToolTest extends ScribeTestCase
{
    use AssertsToolRunKeys;

    public function test_the_tool_reverses_the_payment_and_says_so(): void
    {
        [$invoice, $payment] = $this->paidInvoice('Tool Reversal Customer', 450.0);

        $result = $this->tool()->__invoke(
            payment_id: $payment->getId(),
            reason: 'Cheque 9001 bounced',
            reason_code: 'bounce',
        );

        $this->assertTrue($result['success']);
        $this->assertSame('ok', $result['outcome']);
        $this->assertSame('reversed', $result['status']);
        $this->assertSame(PaymentStatusEnum::REVERSED, $payment->refresh()->status);
        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->refresh()->document_status);
        $this->assertSame(
            ReversalReasonCodeEnum::BOUNCE,
            $invoice->allocations()->sole()->reversal_reason_code
        );
    }

    public function test_a_second_call_is_refused_as_a_failure_not_a_success(): void
    {
        [, $payment] = $this->paidInvoice('Tool Repeat Customer', 80.0);
        $this->tool()->__invoke(payment_id: $payment->getId(), reason: 'Duplicate');

        $again = $this->tool()->__invoke(payment_id: $payment->getId(), reason: 'Duplicate');

        $this->assertFalse($again['success']);
        $this->assertSame('denied', $again['outcome']);
        $this->assertStringContainsString('already reversed', $again['error']);
    }

    public function test_a_payment_of_another_company_is_not_found(): void
    {
        [$invoice, $payment] = $this->paidInvoice('Tool Foreign Customer', 70.0);
        Payment::query()->whereKey($payment->getId())->update(['companies_id' => $this->company->getId() + 1_000_000]);

        $result = $this->tool()->__invoke(payment_id: $payment->getId(), reason: 'Not mine');

        $this->assertSame('not_found', $result['outcome']);
        $this->assertSame(InvoiceDocumentStatusEnum::PAID, $invoice->refresh()->document_status);
    }

    public function test_an_unknown_reason_code_reverses_nothing(): void
    {
        [, $payment] = $this->paidInvoice('Tool Bad Code Customer', 60.0);

        $result = $this->tool()->__invoke(payment_id: $payment->getId(), reason: 'Bounced', reason_code: 'whatever');

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_args', $result['outcome']);
        $this->assertSame(PaymentStatusEnum::CLEARED, $payment->refresh()->status);
    }

    public function test_the_tool_keys_its_run_budget_by_inputs(): void
    {
        $this->assertRunKeyFollowsInputs(new ReversePaymentTool());
    }

    private function tool(): ReversePaymentTool
    {
        return new ReversePaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);
    }

    /**
     * @return array{0: Invoice, 1: Payment}
     */
    private function paidInvoice(string $customer, float $amount): array
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization($customer), $amount);
        $payment = new AllocateInvoicePaymentAction(
            invoice: $invoice,
            amountNative: $amount,
            method: PaymentMethodEnum::CHECK,
            user: static::$cachedUser,
        )->execute()->payment;

        return [$invoice, $payment];
    }
}
