<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Kanvas\Insurance\Concerns\ChargesInsuranceInstallment;
use Kanvas\Insurance\Exceptions\InsuranceValidationException;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;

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
        return $this->whileHoldingTheCharge($this->installment, fn (): ThreeDSResult => $this->finalize());
    }

    private function finalize(): ThreeDSResult
    {
        $payment = $this->installment->payment
            ?? throw new InsuranceValidationException('No payment has been started for this installment.');
        $order = $this->installment->order;

        $result = $payment->isPaid()
            ? $this->alreadyPaid()
            : $this->threeDSProcessor($order, $payment->paymentMethod)
                ->finalizeChallenge($payment, $order, $this->context);

        return $this->settleWhenPaid($this->installment, $payment, $result);
    }
}
