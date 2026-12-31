<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations\Payments;

use App\GraphQL\Souk\Concerns\AuthorizesPaymentOperations;
use DomainException;
use Exception;
use Kanvas\Apps\Models\Apps;
use Kanvas\Payments\Actions\CreatePaymentMethodAction;
use Kanvas\Payments\DataTransferObjet\PaymentMethod as PaymentMethodData;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Actions\CreatePaymentAction;
use Kanvas\Souk\Payments\Actions\EnforceCardVelocityLimitAction;
use Kanvas\Souk\Payments\Actions\SendPaymentReceiptAction;
use Kanvas\Souk\Payments\Contracts\ThreeDSProcessorInterface;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Exceptions\CardVelocityExceededException;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Souk\Payments\Processors\ProcessorFactory;
use RuntimeException;

class PaymentProcessorMutation
{
    use AuthorizesPaymentOperations;

    public function processPayment(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $payment = null;

        try {
            $payment = Payments::getForShopper((int) $request['paymentId'], $user, $app);

            if ($payment->isPaid()) {
                return ['status' => 'error', 'message' => 'Payment is already paid'];
            }

            $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');

            if ($order->isPaid()) {
                return ['status' => 'error', 'message' => 'Order is already paid'];
            }

            new EnforceCardVelocityLimitAction($payment)->execute();

            $processor = ProcessorFactory::make(self::processorOf($payment), $app, $payment->company);

            $previousStatus = $payment->status;
            $payment->update(['status' => PaymentStatusEnum::PROCESSING->value]);

            // Explicit argument wins over the flag stored at addPaymentToOrder time.
            $context = [];
            if (isset($request['use_hold'])) {
                $context['use_hold'] = (bool) $request['use_hold'];
            } elseif (isset($payment->metadata['use_hold'])) {
                $context['use_hold'] = (bool) $payment->metadata['use_hold'];
            }

            $result = $processor->authorize($payment, $order, $context);

            return [
                'status' => $result->success ? 'success' : 'error',
                'message' => $result->message,
                'payment' => $payment->fresh(),
                'data' => $result->raw,
            ];
        } catch (CardVelocityExceededException $e) {
            throw $e;
        } catch (DomainException $e) {
            $payment->update(['status' => $previousStatus]);

            return ['status' => 'error', 'message' => $e->getMessage(), 'data' => []];
        } catch (Exception $e) {
            $payment?->update(['status' => PaymentStatusEnum::FAILED->value]);

            return ['status' => 'error', 'message' => $e->getMessage(), 'data' => []];
        }
    }

    public function capturePayment(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();

        if (! $this->canOperatePayments($user, $app)) {
            return self::adminOnly();
        }

        try {
            $payment = Payments::getByIdFromCompanyApp((int) $request['paymentId'], $user->getCurrentCompany(), $app);

            if ($payment->status !== PaymentStatusEnum::AUTHORIZED->value) {
                return ['status' => 'error', 'message' => 'Payment is not in authorized status. Current status: ' . $payment->status];
            }

            $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');
            $amount = isset($request['amount']) ? (float) $request['amount'] : null;

            $processor = ProcessorFactory::make(self::processorOf($payment), $app, $payment->company);
            $result = $processor->capture($payment, $order, $amount);

            return [
                'status' => $result->success ? 'success' : 'error',
                'message' => $result->message,
                'payment' => $payment->fresh(),
                'data' => $result->raw,
            ];
        } catch (Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage(), 'data' => []];
        }
    }

    public function refundPayment(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();

        if (! $this->canOperatePayments($user, $app)) {
            return self::adminOnly();
        }

        try {
            $payment = Payments::getByIdFromCompanyApp((int) $request['paymentId'], $user->getCurrentCompany(), $app);

            if (! in_array($payment->status, [PaymentStatusEnum::PAID->value, PaymentStatusEnum::AUTHORIZED->value])) {
                return ['status' => 'error', 'message' => 'Payment cannot be refunded. Current status: ' . $payment->status];
            }

            $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');
            $amount = isset($request['amount']) ? (float) $request['amount'] : null;

            $processor = ProcessorFactory::make(self::processorOf($payment), $app, $payment->company);
            $result = $processor->refund($payment, $order, $amount, [
                'user' => $user,
                'reason' => $request['reason'] ?? null,
                'note' => $request['note'] ?? null,
                'idempotency_key' => $request['idempotency_key'] ?? null,
            ]);

            return [
                'status' => $result->success ? 'success' : 'error',
                'message' => $result->message,
                'payment' => $payment->fresh(),
                'data' => $result->raw,
            ];
        } catch (Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage(), 'data' => []];
        }
    }

    public function voidPayment(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();

        if (! $this->canOperatePayments($user, $app)) {
            return self::adminOnly();
        }

        try {
            $payment = Payments::getByIdFromCompanyApp((int) $request['paymentId'], $user->getCurrentCompany(), $app);
            $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');

            $processor = ProcessorFactory::make(self::processorOf($payment), $app, $payment->company);
            $result = $processor->void($payment, $order);

            return [
                'status' => $result->success ? 'success' : 'error',
                'message' => $result->message,
                'payment' => $payment->fresh(),
                'data' => $result->raw,
            ];
        } catch (Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage(), 'data' => []];
        }
    }

    public function startChallenge(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();

        try {
            $payment = Payments::getForShopper((int) $request['paymentId'], $user, $app);

            if ($payment->isPaid()) {
                return ['success' => true, 'message' => 'Payment is already paid', 'status' => PaymentStatusEnum::PAID->value, 'data' => []];
            }

            if ($payment->status === PaymentStatusEnum::AUTHORIZED->value) {
                return ['success' => true, 'message' => 'Payment is already authorized', 'status' => PaymentStatusEnum::AUTHORIZED->value, 'data' => []];
            }

            $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');

            if ($order->isPaid()) {
                return ['success' => true, 'message' => 'Order is already paid', 'status' => PaymentStatusEnum::PAID->value, 'data' => []];
            }

            new EnforceCardVelocityLimitAction($payment)->execute();

            $context = ['browser_info' => $request['browserInfo'] ?? []];
            $result = $this->resolveThreeDSProcessor($payment, $app)->startChallenge($payment, $order, $context);
            $this->sendReceiptWhenPaid($order, $payment, $result);

            return [
                'success' => $result->success,
                'message' => $result->message,
                'status' => $result->status,
                'data' => array_merge($result->data, ['raw' => $result->raw]),
            ];
        } catch (CardVelocityExceededException $e) {
            throw $e;
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'status' => PaymentStatusEnum::FAILED->value, 'data' => null];
        }
    }

    public function startChallengeWithCard(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $cardData = $request['paymentData'];

        try {
            $order = Order::getPayableById((int) $request['orderId'], $user, $app);

            if ($order->isPaid()) {
                return ['success' => true, 'message' => 'Order is already paid', 'status' => PaymentStatusEnum::PAID->value, 'data' => []];
            }

            if ($order->hasAuthorizedPayment()) {
                return ['success' => true, 'message' => 'Order already has an authorized payment', 'status' => PaymentStatusEnum::AUTHORIZED->value, 'data' => []];
            }

            $payment = $this->findOrCreatePayment($cardData, $order, $app, $user);

            if ($payment->isPaid()) {
                return ['success' => true, 'message' => 'Payment is already paid', 'status' => PaymentStatusEnum::PAID->value, 'data' => []];
            }

            // Card number and CVV are passed in-memory only — never persisted to DB (PCI DSS).
            // We populate two shapes because the 3DS processors haven't converged yet:
            //   - Azul reads flat keys ($context['card_number'], 'cvc', 'browser_info').
            //   - PayWay reads a nested 'card' array (number/cvv/expiration_date + billing fields
            //     used for datos3ds). Drop the flat keys once Azul is migrated.
            $cardNumber = preg_replace('/\s+/', '', $cardData['number']);
            $context = [
                'card_number' => $cardNumber,
                'cvc' => $cardData['cvv'] ?? null,
                'browser_info' => $cardData['browser_info'] ?? [],
                'save_card' => (bool) ($cardData['save_card'] ?? false),
                'card' => [
                    'number' => $cardNumber,
                    'cvv' => $cardData['cvv'] ?? null,
                    'expiration_date' => $cardData['expiration_date'] ?? null,
                    'firstname' => $cardData['firstname'] ?? null,
                    'lastname' => $cardData['lastname'] ?? null,
                    'address' => $cardData['address'] ?? null,
                    'phone' => $cardData['phone'] ?? null,
                    'country' => $cardData['country'] ?? null,
                    'zip_code' => $cardData['zip_code'] ?? null,
                ],
            ];

            new EnforceCardVelocityLimitAction($payment)->execute();

            $result = $this->resolveThreeDSProcessor($payment, $app)->startChallenge($payment, $order, $context);
            $this->sendReceiptWhenPaid($order, $payment, $result);

            return [
                'success' => $result->success,
                'message' => $result->message,
                'status' => $result->status,
                'data' => [
                    ...$result->data,
                    'raw' => $result->raw,
                    'payment_id' => $payment->id,
                ],
            ];
        } catch (CardVelocityExceededException $e) {
            throw $e;
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'status' => PaymentStatusEnum::FAILED->value,
                'data' => null,
            ];
        }
    }

    /**
     * Find an existing in-progress payment for the order (retry after 3DS method step)
     * or create a new one. Only non-sensitive metadata is stored (last 4, billing address).
     */
    private function findOrCreatePayment(
        array $cardData,
        Order $order,
        Apps $app,
        mixed $user
    ): Payments {
        $existing = $order->payments()
            ->with('paymentMethod')
            ->whereIn('status', PaymentStatusEnum::awaitingPayer())
            ->latest()
            ->get()
            ->first(fn (Payments $payment): bool => ! $payment->hasCardOfAnother($user));

        if ($existing) {
            return $existing;
        }

        $cardNumber = preg_replace('/\s+/', '', $cardData['number']);
        $processorName = $cardData['processor'];

        $paymentMethod = new CreatePaymentMethodAction(new PaymentMethodData(
            app: $app,
            user: $user,
            company: $order->company,
            payment_ending_numbers: substr($cardNumber, -4),
            payment_methods_brand: '',
            expiration_date: $cardData['expiration_date'],
            zip_code: $cardData['zip_code'] ?? '',
            processor: $processorName,
            metadata: [
                'firstname' => $cardData['firstname'] ?? null,
                'lastname' => $cardData['lastname'] ?? null,
                'address' => $cardData['address'] ?? null,
                'city' => $cardData['city'] ?? null,
                'state' => $cardData['state'] ?? null,
                'zip_code' => $cardData['zip_code'] ?? null,
                'country' => $cardData['country'] ?? null,
                'phone' => $cardData['phone'] ?? null,
            ],
        ))->execute();

        $createPayment = new CreatePaymentAction($order, $user);
        $createPayment->runWorkflow = false;

        return $createPayment->execute([
            'payment_methods_id' => $paymentMethod->id,
            'amount' => $order->getTotalDueAmount(),
        ]);
    }

    public function finalizeChallenge(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();

        try {
            $payment = Payments::getForShopper((int) $request['paymentId'], $user, $app);

            if ($payment->isPaid()) {
                return ['success' => true, 'message' => 'Payment is already paid', 'status' => PaymentStatusEnum::PAID->value, 'data' => []];
            }

            $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');

            if ($order->isPaid()) {
                return ['success' => true, 'message' => 'Order is already paid', 'status' => PaymentStatusEnum::PAID->value, 'data' => []];
            }

            $context = is_array($request['metadata'] ?? null) ? $request['metadata'] : [];
            $result = $this->resolveThreeDSProcessor($payment, $app)->finalizeChallenge($payment, $order, $context);
            $this->sendReceiptWhenPaid($order, $payment, $result);

            return [
                'success' => $result->success,
                'message' => $result->message,
                'status' => $result->status,
                'data' => array_merge($result->data, ['raw' => $result->raw]),
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'status' => PaymentStatusEnum::FAILED->value, 'data' => null];
        }
    }

    public function verifyPayment(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $user = auth()->user();

        try {
            if (isset($request['paymentId'])) {
                $payment = Payments::getForShopper((int) $request['paymentId'], $user, $app);
                $order = $payment->payable ?? throw new RuntimeException('Order not found for this payment');
            } else {
                $order = Order::getPayableById((int) $request['orderId'], $user, $app);

                $payment = Payments::getLatestForEntity($order, [PaymentStatusEnum::PAID->value])
                    ?? throw new RuntimeException('No payment found for this order');
                $payment = Payments::getForShopper($payment->getId(), $user, $app);
            }

            $processor = ProcessorFactory::make(self::processorOf($payment), $app, $payment->company);
            $result = $processor->verify($payment, $order);

            return [
                'status' => $result->success ? 'success' : 'error',
                'message' => $result->message,
                'iso_code' => $result->isoCode,
                'transaction_id' => $result->transactionId,
                'data' => $result->raw,
            ];
        } catch (Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    private function sendReceiptWhenPaid(Order $order, Payments $payment, ThreeDSResult $result): void
    {
        if ($result->status !== PaymentStatusEnum::PAID->value) {
            return;
        }

        SendPaymentReceiptAction::trySend($order, $payment);
    }

    private function resolveThreeDSProcessor(Payments $payment, Apps $app): ThreeDSProcessorInterface
    {
        $processorName = self::processorOf($payment);
        $processor = ProcessorFactory::make($processorName, $app, $payment->company);

        if (! ($processor instanceof ThreeDSProcessorInterface)) {
            throw new RuntimeException("Processor '{$processorName}' does not support 3DS");
        }

        return $processor;
    }

    private static function processorOf(Payments $payment): string
    {
        return $payment->processorName()
            ?? throw new RuntimeException('This payment was not made through a processor');
    }

    private static function adminOnly(): array
    {
        return ['status' => 'error', 'message' => 'Only administrators can do this.', 'data' => []];
    }
}
