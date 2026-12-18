<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Concerns;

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
    private function threeDSProcessor(Order $order, ?PaymentMethods $paymentMethod): ThreeDSProcessorInterface
    {
        $processor = ProcessorFactory::make($paymentMethod?->processor ?? '', $order->app, $order->company);

        if (! $processor instanceof ThreeDSProcessorInterface) {
            throw new InsuranceValidationException('This payment method does not support secure payments.');
        }

        return $processor;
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
