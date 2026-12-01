<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\Payments;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Scribe\Concerns\ReadsPaymentInput;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Payments\Actions\ApplyCustomerCreditAction;
use Kanvas\Scribe\Payments\Actions\RecordCustomerPrepaymentAction;
use Kanvas\Scribe\Payments\Actions\RefundCustomerCreditAction;
use Kanvas\Scribe\Payments\Models\Payment;

class CustomerCreditMutation
{
    use ReadsPaymentInput;
    use ResolvesActingContext;

    public function apply(mixed $rootValue, array $request): InvoicePaymentAllocation
    {
        $ctx = $this->actingContext();

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['invoice_id'], $ctx->company, $ctx->app);

        /** @var Payment $credit */
        $credit = Payment::getByIdFromCompanyApp((int) $request['payment_id'], $ctx->company, $ctx->app);

        return new ApplyCustomerCreditAction(
            invoice: $invoice,
            credit: $credit,
            amountNative: (float) $request['amount_native'],
            user: $ctx->user,
        )->execute();
    }

    public function recordPrepayment(mixed $rootValue, array $request): Payment
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        /** @var Organization $customer */
        $customer = Organization::getByIdFromCompanyApp(
            (int) $input['customer_organization_id'],
            $ctx->company,
            $ctx->app
        );

        $proof = $this->paymentProof($input, $ctx);

        $payment = new RecordCustomerPrepaymentAction(
            customer: $customer,
            amountNative: (float) $input['amount_native'],
            currency: (string) $input['currency'],
            method: $this->paymentMethod($input),
            bankAccountId: $this->paymentBankAccount($input, $ctx)?->getId(),
            reference: $input['reference'] ?? null,
            paidAt: $this->paidAt($input),
            user: $ctx->user,
            fxRateToBase: isset($input['fx_rate_to_base']) ? (float) $input['fx_rate_to_base'] : null,
        )->execute();

        if ($proof !== null) {
            $payment->addFile($proof, Payment::PROOF_FILE);
        }

        return $payment;
    }

    public function refund(mixed $rootValue, array $request): Payment
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        /** @var Payment $credit */
        $credit = Payment::getByIdFromCompanyApp((int) $request['payment_id'], $ctx->company, $ctx->app);

        return new RefundCustomerCreditAction(
            credit: $credit,
            amountNative: (float) $input['amount_native'],
            method: $this->paymentMethod($input),
            bankAccountId: $this->paymentBankAccount($input, $ctx)?->getId(),
            reference: $input['reference'] ?? null,
            paidAt: $this->paidAt($input),
            user: $ctx->user,
        )->execute();
    }
}
