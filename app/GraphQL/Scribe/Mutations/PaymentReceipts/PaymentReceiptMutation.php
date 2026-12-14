<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\PaymentReceipts;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Kanvas\Scribe\PaymentReceipts\Actions\CreatePaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\Actions\SendPaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\DataTransferObject\PaymentReceipt as PaymentReceiptData;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use Kanvas\Scribe\PaymentReceipts\Services\PaymentReceiptPdfService;
use Kanvas\Scribe\Payments\Models\Payment;

class PaymentReceiptMutation
{
    use ResolvesActingContext;

    public function issue(mixed $rootValue, array $request): PaymentReceipt
    {
        $ctx = $this->actingContext();
        $input = $request['input'] ?? [];

        /** @var Payment $payment */
        $payment = Payment::getByIdFromCompanyApp((int) $request['payment_id'], $ctx->company, $ctx->app);

        $receipt = new CreatePaymentReceiptAction(
            new PaymentReceiptData(
                app: $ctx->app,
                company: $ctx->company,
                user: $ctx->user,
                payment: $payment,
                receivingBank: $input['receiving_bank'] ?? null,
                transferScope: isset($input['transfer_scope'])
                    ? TransferScopeEnum::from($input['transfer_scope'])
                    : null,
                payerBank: $input['payer_bank'] ?? null,
                instrumentNumber: $input['instrument_number'] ?? null,
                instrumentDate: isset($input['instrument_date']) ? Carbon::parse($input['instrument_date']) : null,
                receivedBy: $input['received_by'] ?? null,
            )
        )->execute();

        new PaymentReceiptPdfService($receipt)->existingOrGenerate($ctx->user);

        return $receipt;
    }

    public function send(mixed $rootValue, array $request): PaymentReceipt
    {
        $ctx = $this->actingContext();

        /** @var PaymentReceipt $receipt */
        $receipt = PaymentReceipt::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new SendPaymentReceiptAction(
            receipt: $receipt,
            user: $ctx->user,
            recipients: $request['recipients'] ?? [],
            message: $request['message'] ?? null,
        )->execute();
    }
}
