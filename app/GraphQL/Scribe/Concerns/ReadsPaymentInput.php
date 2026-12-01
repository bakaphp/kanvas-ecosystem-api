<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Concerns;

use App\GraphQL\Concerns\ActingContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Scribe\Banking\Models\BankAccount;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;

/**
 * The fields every payment input shares, read one way: an invoice payment, a bill payment, a prepayment and a
 * refund. A bank account and a proof file are looked up in the caller's own company, never taken as a bare id.
 */
trait ReadsPaymentInput
{
    /**
     * @param array<string, mixed> $input
     */
    protected function paymentMethod(array $input): PaymentMethodEnum
    {
        return isset($input['method'])
            ? PaymentMethodEnum::from((string) $input['method'])
            : PaymentMethodEnum::MANUAL;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function paidAt(array $input): ?Carbon
    {
        return isset($input['paid_at']) ? Carbon::parse((string) $input['paid_at']) : null;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function paymentBankAccount(array $input, ActingContext $ctx): ?BankAccount
    {
        return isset($input['bank_account_id'])
            ? $this->paymentInputRecord(BankAccount::class, (int) $input['bank_account_id'], $ctx)
            : null;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function paymentProof(array $input, ActingContext $ctx): ?Filesystem
    {
        return isset($input['proof_filesystem_id'])
            ? $this->paymentInputRecord(Filesystem::class, (int) $input['proof_filesystem_id'], $ctx)
            : null;
    }

    /**
     * @template TModel of Model
     *
     * @param class-string<TModel> $modelClass
     *
     * @return TModel
     */
    private function paymentInputRecord(string $modelClass, int $id, ActingContext $ctx): Model
    {
        $record = $modelClass::getByIdFromCompanyApp($id, $ctx->company, $ctx->app);

        // The getter's company-model scope widens under an app key; payment references must stay local.
        if ((int) $record->companies_id !== (int) $ctx->company->getId()) {
            throw new ModelNotFoundException(
                "No {$modelClass} record found with ID {$id} for Company ID {$ctx->company->getId()}"
            );
        }

        return $record;
    }
}
