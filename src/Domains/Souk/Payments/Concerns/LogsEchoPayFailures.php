<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Concerns;

use Baka\Support\Str;
use GuzzleHttp\Exception\RequestException;
use Kanvas\Connectors\EchoPay\DataTransferObject\ConsumerAuthentication;
use Kanvas\Connectors\EchoPay\Exceptions\EchoPayException;
use Kanvas\Souk\Orders\Enums\OrderFulfillmentStatusEnum;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Throwable;

trait LogsEchoPayFailures
{
    protected function reportUnlessDecline(Throwable $e): void
    {
        if ($e instanceof EchoPayException && ! $e->isGatewayFailure()) {
            return;
        }

        report($e);
    }

    protected function paymentFailure(Throwable $e, ?string $message = null): PaymentFailure
    {
        if ($e instanceof EchoPayException) {
            return $e->toPaymentFailure();
        }

        return new PaymentFailure(code: class_basename($e), message: $message ?? $e->getMessage());
    }

    protected function resolveErrorMessage(Throwable $e): string
    {
        if ($e instanceof RequestException && $e->hasResponse()) {
            $message = json_decode((string) $e->getResponse()->getBody())->message ?? null;

            return is_string($message) ? $message : $e->getMessage();
        }

        return $e->getMessage();
    }

    protected function resolveGatewayMessageBody(Throwable $e): mixed
    {
        if ($e instanceof RequestException && $e->hasResponse()) {
            return json_decode((string) $e->getResponse()->getBody())->data ?? [];
        }

        return [];
    }

    protected function logPaymentError(
        Payments $payment,
        Throwable $e,
        array $context,
        ?string $errorMessage = null,
        ?ConsumerAuthentication $consumerData = null
    ): void {
        $isPostAuthorization = isset($context['context']);

        $payment->addLog(
            'payment_error',
            $isPostAuthorization
                ? $context
                : [...$context, 'three_ds' => $this->threeDsContext($consumerData, $e)],
            $this->paymentFailure($e, $errorMessage)
        );
    }

    protected function threeDsContext(
        ?ConsumerAuthentication $consumerData = null,
        ?Throwable $error = null,
        array $response = []
    ): array {
        $body = $error instanceof EchoPayException ? $error->getErrorBody() : $response;
        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        $authentication = $consumerData?->toArray()
            ?? (is_array($data['consumerAuthenticationInformation'] ?? null)
                ? $data['consumerAuthenticationInformation']
                : []);

        return [
            'veres_enrolled' => Str::trimmedScalarOrNull($authentication['veresEnrolled'] ?? null),
            'directory_error_code' => Str::trimmedScalarOrNull($authentication['directoryServerErrorCode'] ?? null),
            'directory_error_message' => Str::trimmedScalarOrNull(
                $authentication['directoryServerErrorDescription'] ?? null
            ),
            'pares_status' => Str::trimmedScalarOrNull($authentication['paresStatus'] ?? null),
            'trans_status_reason' => Str::trimmedScalarOrNull(
                $authentication['transStatusReason'] ?? $authentication['signedParesStatusReason'] ?? null
            ),
            'authentication_result' => Str::trimmedScalarOrNull($authentication['authenticationResult'] ?? null),
            'eci' => Str::trimmedScalarOrNull($authentication['eci'] ?? $authentication['eciRaw'] ?? null),
            'decision_status' => Str::trimmedScalarOrNull($data['status'] ?? null),
            'decision_reason' => Str::trimmedScalarOrNull($data['errorInformation']['reason'] ?? null),
            'processor_response_code' => Str::trimmedScalarOrNull(
                $data['processorInformation']['responseCode'] ?? null
            ),
        ];
    }

    protected function extractErrorsFromEnrollment(array $responseResult): array
    {
        $data = [
            'message' => '',
            'code' => '',
        ];

        if (isset($responseResult['errorInformation']) && is_array($responseResult['errorInformation'])) {
            $data['message'] = (string) ($responseResult['errorInformation']['message'] ?? '');
            $data['code'] = (string) ($responseResult['errorInformation']['reason'] ?? '');
        }

        return $data;
    }

    protected function logAuthenticationFailure(
        Payments $payment,
        array $enrollmentData,
        ConsumerAuthentication $consumerAuthentication,
        array $errors
    ): void {
        $payment->addLog(
            'payment_authentication_failed',
            [
                'order_id' => $payment->payable->id,
                'amount' => $payment->amount,
                'enrollment_status' => $enrollmentData['status'] ?? null,
                'reason' => $errors['code'],
                'message' => $errors['message'],
                'pares_status' => $consumerAuthentication->paresStatus,
                'eci' => $consumerAuthentication->resolvedEci(),
                'authentication_transaction_id' => $consumerAuthentication->authenticationTransactionId,
                'request_id' => $enrollmentData['id'] ?? null,
                'three_ds' => $this->threeDsContext($consumerAuthentication, response: $enrollmentData),
            ],
            new PaymentFailure(
                code: Str::trimToNull($errors['code']),
                message: Str::trimToNull($errors['message']),
            ),
        );
    }

    protected function failAuthentication(
        Payments $payment,
        string $stage,
        array $metadata,
        PaymentFailure $failure,
        ?Throwable $error = null
    ): void {
        $payment->status = PaymentStatusEnum::FAILED->value;
        $payment->addMetadata($metadata);
        $payment->save();

        $payment->addLog(
            'payment_authentication_error',
            [
                'order_id' => $payment->payable->id,
                'amount' => $payment->amount,
                'stage' => $stage,
                'error' => $failure->message,
                'three_ds' => $this->threeDsContext(error: $error),
            ],
            $failure,
        );

        $this->cancelOrderAfterDecline($payment->payable);
    }

    protected function cancelOrderAfterDecline(Order $order): void
    {
        $order->updateQuietly([
            'status' => OrderStatusEnum::FAILED->value,
            'fulfillment_status' => OrderFulfillmentStatusEnum::CANCELLED->value,
        ]);
    }
}
