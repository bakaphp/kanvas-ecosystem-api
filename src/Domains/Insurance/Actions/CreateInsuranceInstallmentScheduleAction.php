<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Enums\InsuranceOrderOriginEnum;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Insurance\Services\InsuranceOrderMetadata;
use Kanvas\Souk\Orders\Models\Order;

class CreateInsuranceInstallmentScheduleAction
{
    public function __construct(
        private readonly Order $order,
    ) {
    }

    public function execute(): int
    {
        $term = InsuranceOrderMetadata::paymentTermOf($this->order->metadata);
        $step = $term?->monthsBetweenInstallments();

        if ($term === null || $step === null || InsuranceOrderOriginEnum::isRegistered($this->order)) {
            return 0;
        }

        if (InsuranceInstallment::query()->where('orders_id', $this->order->getId())->exists()) {
            return 0;
        }

        $start = $this->policyStart();
        $total = $term->installments();

        try {
            DB::connection('insurance')->transaction(function () use ($start, $step, $total): void {
                for ($number = 2; $number <= $total; $number++) {
                    InsuranceInstallment::query()->create([
                        'apps_id' => $this->order->apps_id,
                        'companies_id' => $this->order->companies_id,
                        'orders_id' => $this->order->getId(),
                        'number' => $number,
                        'total_installments' => $total,
                        'amount' => $this->order->getTotalDueAmount(),
                        'currency' => $this->order->currency,
                        'due_date' => $start->copy()->addMonthsNoOverflow(($number - 1) * $step)->toDateString(),
                        'status' => InsuranceInstallmentStatusEnum::PENDING->value,
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return 0;
        }

        return $total - 1;
    }

    private function policyStart(): Carbon
    {
        $startAt = InsuranceOrderMetadata::startAtOf($this->order->metadata);

        return $startAt === null ? Carbon::today() : Carbon::parse($startAt)->startOfDay();
    }
}
