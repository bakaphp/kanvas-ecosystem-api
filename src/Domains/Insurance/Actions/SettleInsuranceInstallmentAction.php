<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Baka\Support\Money;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Insurance\Contracts\PaymentReportProviderInterface;
use Kanvas\Insurance\Enums\InsuranceCustomFieldEnum;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Insurance\Notifications\InsuranceInstallmentUnreportedNotification;
use Kanvas\Insurance\Providers\InsuranceProviderFactory;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Models\Payments;
use Throwable;

class SettleInsuranceInstallmentAction
{
    public function __construct(
        private readonly InsuranceInstallment $installment,
        private readonly Payments $payment,
    ) {
    }

    public function execute(): InsuranceInstallment
    {
        if (! $this->claim()) {
            return $this->installment->refresh();
        }

        $this->installment->refresh();
        $order = $this->installment->order;
        $failure = $this->reportToInsurer($order);

        if ($failure === null) {
            $this->installment->update(['reported_at' => now()]);

            return $this->installment;
        }

        $this->installment->update([
            'status' => InsuranceInstallmentStatusEnum::PAID_UNREPORTED->value,
            'report_error' => $failure,
        ]);
        $this->alertOwner($order, $failure);

        return $this->installment;
    }

    private function claim(): bool
    {
        return InsuranceInstallment::query()
            ->whereKey($this->installment->getId())
            ->where('status', InsuranceInstallmentStatusEnum::PENDING->value)
            ->update([
                'status' => InsuranceInstallmentStatusEnum::PAID->value,
                'payments_id' => $this->payment->getId(),
                'paid_at' => now(),
            ]) === 1;
    }

    private function reportToInsurer(Order $order): ?string
    {
        try {
            $provider = InsuranceProviderFactory::forOrder($order);

            if (! $provider instanceof PaymentReportProviderInterface) {
                return $provider->name() . ' does not accept payment reports';
            }

            $report = new BuildInsurancePaymentReportAction(
                order: $order,
                payment: $this->payment,
                amount: $this->installment->amount,
            )->execute();
            $result = $provider->invoicePolicy($order, $report);

            return $result->success ? null : $result->message;
        } catch (ValidationException $e) {
            return $e->getMessage();
        } catch (Throwable $e) {
            report($e);

            return $e->getMessage();
        }
    }

    private function alertOwner(Order $order, string $reason): void
    {
        $owner = $order->company->user;

        if ($owner === null) {
            return;
        }

        try {
            $owner->notify(new InsuranceInstallmentUnreportedNotification($order, [
                'policyNumber' => (string) $order->get(InsuranceCustomFieldEnum::POLICY_NUMBER->value),
                'insured' => (string) $order->user?->fullName(),
                'installmentNumber' => $this->installment->number,
                'totalInstallments' => $this->installment->total_installments,
                'amount' => Money::plain($this->installment->amount),
                'currency' => (string) $this->installment->currency,
                'authorizationCode' => (string) $this->payment->authorization_code,
                'orderNumber' => (string) $order->order_number,
                'reason' => $reason,
            ]));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
