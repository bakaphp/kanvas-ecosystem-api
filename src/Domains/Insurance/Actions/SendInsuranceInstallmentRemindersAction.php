<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Money;
use Illuminate\Support\Carbon;
use Kanvas\Insurance\Enums\InsuranceCustomFieldEnum;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Enums\InsuranceStatusEnum;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Insurance\Notifications\InsuranceInstallmentReminderNotification;
use Kanvas\Insurance\Services\InsuranceInstallments;
use Kanvas\Insurance\Services\InsuranceStatus;
use Throwable;

class SendInsuranceInstallmentRemindersAction
{
    private const int CHUNK_SIZE = 100;

    public function __construct(
        private readonly AppInterface $app,
        private readonly Carbon $today,
    ) {
    }

    public function execute(): int
    {
        $offsetByDate = $this->offsetByDate();
        $sent = 0;

        InsuranceInstallment::query()
            ->fromApp($this->app)
            ->notDeleted()
            ->where('status', InsuranceInstallmentStatusEnum::PENDING->value)
            ->whereIn('due_date', array_keys($offsetByDate))
            ->with('order.user')
            ->chunkById(self::CHUNK_SIZE, function ($installments) use ($offsetByDate, &$sent): void {
                foreach ($installments as $installment) {
                    $offset = $offsetByDate[$installment->due_date->toDateString()];

                    try {
                        $sent += $this->remind($installment, $offset) ? 1 : 0;
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $sent;
    }

    private function remind(InsuranceInstallment $installment, int $daysUntilDue): bool
    {
        $marker = InsuranceInstallments::marker($installment, $daysUntilDue);
        $order = $installment->order;
        $user = $order?->user;

        if ($installment->hasSentReminder($marker) || $user === null) {
            return false;
        }

        if (InsuranceStatus::of($order) !== InsuranceStatusEnum::POLICY_ACTIVE) {
            return false;
        }

        $user->notify(new InsuranceInstallmentReminderNotification(
            $order,
            $this->data($installment, $daysUntilDue),
            $daysUntilDue,
        ));
        $installment->markReminderSent($marker);

        return true;
    }

    private function data(InsuranceInstallment $installment, int $daysUntilDue): array
    {
        $order = $installment->order;

        return [
            'insured' => (string) $order->user?->fullName(),
            'policyNumber' => (string) $order->get(InsuranceCustomFieldEnum::POLICY_NUMBER->value),
            'installmentNumber' => $installment->number,
            'totalInstallments' => $installment->total_installments,
            'amount' => Money::plain($installment->amount),
            'currency' => (string) $installment->currency,
            'dueDate' => $installment->due_date->toDateString(),
            'daysUntilDue' => $daysUntilDue,
            'order_id' => $order->getId(),
            'installment_id' => $installment->getId(),
        ];
    }

    private function offsetByDate(): array
    {
        $offsets = [];

        foreach (InsuranceInstallments::REMINDER_OFFSETS as $daysUntilDue) {
            $offsets[$this->today->copy()->addDays($daysUntilDue)->toDateString()] = $daysUntilDue;
        }

        return $offsets;
    }
}
