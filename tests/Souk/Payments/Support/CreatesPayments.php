<?php

declare(strict_types=1);

namespace Tests\Souk\Payments\Support;

use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;

trait CreatesPayments
{
    protected function createPayment(
        string $processor = 'portal',
        PaymentStatusEnum $status = PaymentStatusEnum::FAILED,
        ?int $companiesId = null,
        ?int $usersId = null,
        int $payableId = 0
    ): Payments {
        $payment = new Payments();
        $payment->apps_id = app(Apps::class)->getId();
        $payment->companies_id = $companiesId ?? static::$cachedUser->getCurrentCompany()->getId();
        $payment->users_id = $usersId ?? static::$cachedUser->getId();
        $payment->payment_methods_id = 0;
        $payment->payable_id = $payableId;
        $payment->payable_type = Order::class;
        $payment->concept = 'Payment failure test';
        $payment->payment_date = date('Y-m-d');
        $payment->amount = 10.00;
        $payment->currency = 'DOP';
        $payment->status = $status->value;
        $payment->processor = $processor;
        $payment->metadata = ['data' => []];
        $payment->saveOrFail();

        return $payment;
    }
}
