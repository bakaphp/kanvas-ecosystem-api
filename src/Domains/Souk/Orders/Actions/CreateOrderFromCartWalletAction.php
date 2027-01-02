<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Actions;

use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Wallet\Actions\PayFromWalletAction;
use Kanvas\Souk\Wallet\Enums\ConfigurationEnum;
use Kanvas\Souk\Wallet\Traits\HasWalletHolderTrait;
use Kanvas\Users\Repositories\UsersRepository;
use Override;

class CreateOrderFromCartWalletAction extends CreateBaseOrderAction
{
    use HasWalletHolderTrait;

    #[Override]
    public function execute(): Order
    {
        $this->request['input']['reference'] = 'wallet';
        $this->request['paymentGatewayName'] = 'wallet';

        $order = parent::execute();

        $walletTender = (float) ($order->wallet_tender ?? 0.0);

        if ($walletTender > 0.01) {
            $this->settleWalletTenderFromSnapshot($order, $walletTender);
        } else {
            new PayFromWalletAction(
                order: $order,
            )->execute();
        }

        return $order;
    }

    private function settleWalletTenderFromSnapshot(Order $order, float $walletTender): void
    {
        $snapshot = $this->resolveSnapshotForOrder($order);

        if ($snapshot === null) {
            new PayFromWalletAction(order: $order)->execute();

            return;
        }

        $snapshotUuid = $snapshot->uuid;
        $holdWallet = $order->user->createAppWallet($this->app, ['name' => ConfigurationEnum::WALLET_CHECKOUT_HOLD_NAME->value]);

        $alreadySettled = $holdWallet->transactions()
            ->where('meta->snapshot_uuid', $snapshotUuid)
            ->where('meta->type', 'order_payment')
            ->exists();

        if ($alreadySettled) {
            return;
        }

        $holdWallet->withdrawFloat($walletTender, [
            'snapshot_uuid' => $snapshotUuid,
            'type' => 'order_payment',
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'idempotency_key' => 'order_payment_' . $snapshotUuid,
        ]);

        $order->markAsPaid($order->user);
    }

    #[Override]
    protected function requoteShipping(): void
    {
        parent::requoteShipping();

        $this->hasEnoughWalletBalance();
    }

    #[Override]
    protected function isPrepaidAtCheckout(Order $order): bool
    {
        return true;
    }

    protected function hasEnoughWalletBalance(): void
    {
        UsersRepository::belongsToThisApp(
            $this->user,
            $this->app,
            $this->user->getCurrentCompany()
        );

        $requestedCompanies = $this->requestedCompanies();

        foreach ($requestedCompanies as $requestedCompany) {
            CompaniesRepository::userMemberOfCompany($requestedCompany, $this->user);
        }

        $walletHolder = $requestedCompanies[0] ?? $this->getWalletHolder($this->app, $this->user);

        $tag = ConfigurationEnum::WALLET_DEFAULT_NAME->value;
        $wallet = $walletHolder->createAppWallet($this->app, ['name' => $tag]);

        if ($wallet->balanceFloat < $this->cart->getTotal()) {
            throw new ValidationException(
                'Insufficient wallet balance to complete the order.'
                . ' Please add funds to your wallet or choose a different payment method.',
                'wallet_balance_insufficient'
            );
        }
    }
}
