<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\Payments;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Payments\Actions\ApplyCustomerCreditAction;
use Kanvas\Scribe\Payments\Actions\RecordCustomerPrepaymentAction;
use Kanvas\Scribe\Payments\Actions\RefundCustomerCreditAction;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Models\Payment;

class CustomerCreditMutation
{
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

        $proof = isset($input['proof_filesystem_id'])
            ? Filesystem::getByIdFromCompanyApp((int) $input['proof_filesystem_id'], $ctx->company, $ctx->app)
            : null;

        $payment = new RecordCustomerPrepaymentAction(
            customer: $customer,
            amountNative: (float) $input['amount_native'],
            currency: (string) $input['currency'],
            method: $this->method($input),
            bankAccountId: isset($input['bank_account_id']) ? (int) $input['bank_account_id'] : null,
            reference: $input['reference'] ?? null,
            paidAt: isset($input['paid_at']) ? Carbon::parse((string) $input['paid_at']) : null,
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
            method: $this->method($input),
            bankAccountId: isset($input['bank_account_id']) ? (int) $input['bank_account_id'] : null,
            reference: $input['reference'] ?? null,
            paidAt: isset($input['paid_at']) ? Carbon::parse((string) $input['paid_at']) : null,
            user: $ctx->user,
        )->execute();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function method(array $input): PaymentMethodEnum
    {
        return isset($input['method'])
            ? PaymentMethodEnum::from((string) $input['method'])
            : PaymentMethodEnum::MANUAL;
    }
}
