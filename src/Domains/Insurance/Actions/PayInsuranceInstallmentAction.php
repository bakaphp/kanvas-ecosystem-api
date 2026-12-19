<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Actions;

use Baka\Support\Money;
use Illuminate\Support\Str;
use Kanvas\Insurance\Concerns\ChargesInsuranceInstallment;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Enums\InsuranceStatusEnum;
use Kanvas\Insurance\Exceptions\InsuranceValidationException;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Insurance\Services\InsuranceStatus;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Actions\EnforceCardVelocityLimitAction;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;

class PayInsuranceInstallmentAction
{
    use ChargesInsuranceInstallment;

    public const string INSTALLMENT_METADATA_KEY = 'insurance_installments_id';

    private const array IN_PROGRESS = [
        PaymentStatusEnum::PENDING,
        PaymentStatusEnum::WAITING_DEVICE_DATA,
        PaymentStatusEnum::PENDING_AUTHORIZATION,
    ];

    public function __construct(
        private readonly InsuranceInstallment $installment,
        private readonly PaymentMethods $paymentMethod,
        private readonly array $browserInfo = [],
        private readonly ?float $amount = null,
    ) {
    }

    public function execute(): ThreeDSResult
    {
        return $this->whileHoldingTheCharge($this->installment, fn (): ThreeDSResult => $this->charge());
    }

    private function charge(): ThreeDSResult
    {
        $order = $this->installment->order;
        $collected = $this->installment->payment;

        // The money is already taken (a finalize or callback we never settled): a new sale would charge it twice.
        if (! $this->installment->isCollected() && $collected?->isPaid()) {
            return $this->settleWhenPaid($this->installment, $collected, $this->alreadyPaid());
        }

        $this->assertPayable($order);

        $payment = $this->openPayment($order);
        $processor = $this->threeDSProcessor($order, $this->paymentMethod);

        new EnforceCardVelocityLimitAction($payment)->execute();

        $result = $processor->startChallenge($payment, $order, [
            'browser_info' => $this->browserInfo,
            'use_hold' => false,
        ]);

        return $this->settleWhenPaid($this->installment, $payment, $result);
    }

    private function assertPayable(Order $order): void
    {
        if ($this->installment->isCollected()) {
            throw new InsuranceValidationException('This installment is already paid.');
        }

        if (InsuranceStatus::of($order) !== InsuranceStatusEnum::POLICY_ACTIVE) {
            throw new InsuranceValidationException('This policy is not active.');
        }

        $earlierUnpaid = InsuranceInstallment::query()
            ->where('orders_id', $this->installment->orders_id)
            ->where('number', '<', $this->installment->number)
            ->where('status', InsuranceInstallmentStatusEnum::PENDING->value)
            ->notDeleted()
            ->exists();

        if ($earlierUnpaid) {
            throw new InsuranceValidationException('Earlier installments must be paid first.');
        }

        if ($this->amount !== null && Money::cents($this->amount) !== Money::cents($this->installment->amount)) {
            throw new InsuranceValidationException('The amount does not match the installment.');
        }

        if (Money::cents($order->getTotalDueAmount()) !== Money::cents($this->installment->amount)) {
            throw new InsuranceValidationException('This installment cannot be charged right now.');
        }

        if ($order->orderType?->forcesProcessorHold()) {
            throw new InsuranceValidationException('This installment cannot be charged right now.');
        }

        $allowed = $order->orderType?->allowedPaymentProcessors();

        if ($allowed !== null && ! in_array($this->paymentMethod->processor, $allowed, true)) {
            throw new InsuranceValidationException(
                'This installment can only be paid with: ' . implode(', ', $allowed)
            );
        }
    }

    private function openPayment(Order $order): Payments
    {
        $existing = $this->installment->payment;

        $reusable = $existing !== null
            && in_array(PaymentStatusEnum::tryFrom((string) $existing->status), self::IN_PROGRESS, true)
            && (int) $existing->payment_methods_id === $this->paymentMethod->getId();

        if ($reusable) {
            return $existing;
        }

        $payment = $order->payments()->create([
            'amount' => $this->installment->amount,
            'payment_date' => now()->toDateString(),
            'concept' => 'Installment ' . $this->installment->number . '/' . $this->installment->total_installments
                . ' ' . $order->reference,
            'payment_methods_id' => $this->paymentMethod->getId(),
            'idempotency_key' => Str::uuid()->toString(),
            'users_id' => $order->users_id,
            'companies_id' => $order->companies_id,
            'currency' => $this->installment->currency,
            'status' => PaymentStatusEnum::PENDING->value,
            'payment_method' => 'card',
            'payment_method_brand' => $this->paymentMethod->payment_methods_brand,
            'payment_method_last_four' => $this->paymentMethod->payment_ending_numbers,
            'processor' => $this->paymentMethod->processor,
            'metadata' => [
                'use_hold' => false,
                self::INSTALLMENT_METADATA_KEY => $this->installment->getId(),
            ],
        ]);

        $this->installment->update(['payments_id' => $payment->getId()]);

        return $payment;
    }
}
