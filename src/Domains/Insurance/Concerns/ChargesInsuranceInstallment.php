<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Concerns;

use Closure;
use Illuminate\Support\Facades\Cache;
use Kanvas\Insurance\Actions\SettleInsuranceInstallmentAction;
use Kanvas\Insurance\Exceptions\InsuranceValidationException;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Contracts\ThreeDSProcessorInterface;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Souk\Payments\Processors\ProcessorFactory;

trait ChargesInsuranceInstallment
{
    /**
     * One charge attempt per installment at a time: two requests racing here each send
     * their own sale to the processor, and a card that needs no 3DS challenge is charged twice.
     * The lock outlives the processor's own HTTP timeout.
     */
    private function whileHoldingTheCharge(InsuranceInstallment $installment, Closure $charge): ThreeDSResult
    {
        $lock = Cache::lock('insurance:installment:' . $installment->getId() . ':charge', 120);

        if (! $lock->get()) {
            throw new InsuranceValidationException('A payment for this installment is already being processed.');
        }

        try {
            $installment->refresh();

            return $charge();
        } finally {
            $lock->release();
        }
    }

    private function threeDSProcessor(Order $order, ?PaymentMethods $paymentMethod): ThreeDSProcessorInterface
    {
        $processor = ProcessorFactory::make($paymentMethod?->processor ?? '', $order->app, $order->company);

        if (! $processor instanceof ThreeDSProcessorInterface) {
            throw new InsuranceValidationException('This payment method does not support secure payments.');
        }

        return $processor;
    }

    private function alreadyPaid(): ThreeDSResult
    {
        return new ThreeDSResult(true, 'Payment is already paid', PaymentStatusEnum::PAID->value);
    }

    private function settleWhenPaid(
        InsuranceInstallment $installment,
        Payments $payment,
        ThreeDSResult $result
    ): ThreeDSResult {
        if ($result->status === PaymentStatusEnum::PAID->value) {
            new SettleInsuranceInstallmentAction($installment, $payment->refresh())->execute();
        }

        return $result;
    }
}
