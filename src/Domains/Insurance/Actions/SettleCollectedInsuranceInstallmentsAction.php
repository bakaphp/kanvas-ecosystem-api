<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Throwable;

class SettleCollectedInsuranceInstallmentsAction
{
    private const int INTERRUPTED_AFTER_MINUTES = 60;

    public function __construct(
        private readonly AppInterface $app,
    ) {
    }

    public function execute(): int
    {
        $settled = 0;

        $this->withPayment(InsuranceInstallmentStatusEnum::PENDING)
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

        $this->flagInterruptedReports();

        return $settled;
    }

    private function flagInterruptedReports(): void
    {
        $this->withPayment(InsuranceInstallmentStatusEnum::PAID)
            ->whereNull('reported_at')
            ->where('paid_at', '<', now()->subMinutes(self::INTERRUPTED_AFTER_MINUTES))
            ->chunkById(100, function ($installments): void {
                foreach ($installments as $installment) {
                    if ($installment->payment === null) {
                        continue;
                    }

                    try {
                        new SettleInsuranceInstallmentAction($installment, $installment->payment)
                            ->flagInterruptedReport();
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });
    }

    private function withPayment(InsuranceInstallmentStatusEnum $status): Builder
    {
        return InsuranceInstallment::query()
            ->fromApp($this->app)
            ->notDeleted()
            ->where('status', $status->value)
            ->whereNotNull('payments_id')
            ->with('payment');
    }
}
