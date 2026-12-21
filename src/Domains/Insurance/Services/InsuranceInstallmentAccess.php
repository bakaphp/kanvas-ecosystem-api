<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Services;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Collection;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;

class InsuranceInstallmentAccess
{
    public static function ownedOrder(int $orderId, Users $user, AppInterface $app): Order
    {
        $order = Order::getById($orderId, $app);

        if ((int) $order->users_id !== $user->getId()) {
            throw new ModelNotFoundException('Order not found');
        }

        return $order;
    }

    public static function ownedInstallment(int $installmentId, Users $user, AppInterface $app): InsuranceInstallment
    {
        $installment = InsuranceInstallment::query()
            ->fromApp($app)
            ->notDeleted()
            ->whereKey($installmentId)
            ->first();

        if ($installment === null || (int) $installment->order?->users_id !== $user->getId()) {
            throw new ModelNotFoundException('Installment not found');
        }

        return $installment;
    }

    public static function ownedPaymentMethod(int $paymentMethodId, Users $user, AppInterface $app): PaymentMethods
    {
        $paymentMethod = PaymentMethods::query()
            ->fromApp($app)
            ->notDeleted()
            ->where('users_id', $user->getId())
            ->whereKey($paymentMethodId)
            ->first();

        return $paymentMethod ?? throw new ModelNotFoundException('Payment method not found');
    }

    public static function forOrder(Order $order): Collection
    {
        return InsuranceInstallment::query()
            ->fromApp($order->apps_id)
            ->notDeleted()
            ->where('orders_id', $order->getId())
            ->orderBy('number')
            ->get();
    }
}
