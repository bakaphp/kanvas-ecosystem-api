<?php

declare(strict_types=1);

namespace App\GraphQL\Insurance\Mutations;

use App\GraphQL\Concerns\ActingContext;
use App\GraphQL\Concerns\ResolvesActingContext;
use Exception;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Insurance\Actions\FinalizeInsuranceInstallmentPaymentAction;
use Kanvas\Insurance\Actions\PayInsuranceInstallmentAction;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Insurance\Services\InsuranceInstallmentAccess;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;

class InsuranceInstallmentMutation
{
    use ResolvesActingContext;

    public function pay(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();
        $installment = $this->ownedInstallment($request, $ctx);
        $paymentMethod = InsuranceInstallmentAccess::ownedPaymentMethod(
            (int) $request['payment_methods_id'],
            $ctx->user,
            $ctx->app
        );

        return $this->respond($installment, fn (): ThreeDSResult => new PayInsuranceInstallmentAction(
            installment: $installment,
            paymentMethod: $paymentMethod,
            browserInfo: $request['browserInfo'] ?? [],
            amount: isset($request['amount']) ? (float) $request['amount'] : null,
        )->execute());
    }

    public function finalize(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();
        $installment = $this->ownedInstallment($request, $ctx);

        return $this->respond($installment, fn (): ThreeDSResult => new FinalizeInsuranceInstallmentPaymentAction(
            installment: $installment,
            context: is_array($request['metadata'] ?? null) ? $request['metadata'] : [],
        )->execute());
    }

    private function ownedInstallment(array $request, ActingContext $ctx): InsuranceInstallment
    {
        return InsuranceInstallmentAccess::ownedInstallment(
            (int) $request['installment_id'],
            $ctx->user,
            $ctx->app
        );
    }

    private function respond(InsuranceInstallment $installment, callable $run): array
    {
        try {
            $result = $run();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            report($e);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'status' => PaymentStatusEnum::FAILED->value,
                'data' => null,
            ];
        }

        return [
            'success' => $result->success,
            'message' => $result->message,
            'status' => $result->status,
            'data' => [
                ...$result->data,
                'raw' => $result->raw,
                'payment_id' => $installment->fresh()->payments_id,
            ],
        ];
    }
}
