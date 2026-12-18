<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Kanvas\Insurance\Concerns\ChargesInsuranceInstallment;
use Kanvas\Insurance\Exceptions\InsuranceValidationException;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;

class FinalizeInsuranceInstallmentPaymentAction
{
    use ChargesInsuranceInstallment;

    public function __construct(
        private readonly InsuranceInstallment $installment,
        private readonly array $context = [],
    ) {
    }

    public function execute(): ThreeDSResult
    {
        $payment = $this->installment->payment
            ?? throw new InsuranceValidationException('No payment has been started for this installment.');
        $order = $this->installment->order;

        if ($payment->isPaid()) {
            $result = new ThreeDSResult(true, 'Payment is already paid', PaymentStatusEnum::PAID->value);
        } else {
            $result = $this->threeDSProcessor($order, $payment->paymentMethod)
                ->finalizeChallenge($payment, $order, $this->context);
        }

        return $this->settleWhenPaid($this->installment, $payment, $result);
    }
}
