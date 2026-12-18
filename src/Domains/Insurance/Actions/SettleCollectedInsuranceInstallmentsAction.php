<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Baka\Contracts\AppInterface;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Throwable;

class SettleCollectedInsuranceInstallmentsAction
{
    public function __construct(
        private readonly AppInterface $app,
    ) {
    }

    public function execute(): int
    {
        $settled = 0;

        InsuranceInstallment::query()
            ->fromApp($this->app)
            ->notDeleted()
            ->where('status', InsuranceInstallmentStatusEnum::PENDING->value)
            ->whereNotNull('payments_id')
            ->with('payment')
            ->chunkById(100, function ($installments) use (&$settled): void {
                foreach ($installments as $installment) {
                    if ($installment->payment?->status !== PaymentStatusEnum::PAID->value) {
                        continue;
                    }

                    try {
                        new SettleInsuranceInstallmentAction($installment, $installment->payment)->execute();
                        $settled++;
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $settled;
    }
}
