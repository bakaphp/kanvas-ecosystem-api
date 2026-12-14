<?php

declare(strict_types=1);

namespace Kanvas\Connectors\EchoPay\Exceptions;

use Kanvas\Connectors\EchoPay\Services\ShopperMessageResolver;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Throwable;

class EchoPayException extends ValidationException
{
    private const string INVALID_DATA_REASON = 'INVALID_DATA';

    private const string INVALID_CARD_REASON = 'INVALID_CARD';

    private const string CARD_FIELD_PREFIX = 'paymentInformation.card.';

    protected array $errorBody;

    // The HTTP status of the failed call. Kept explicitly because the LightHouseCustomException
    // parent drops the constructor's $code (never passes it to Exception), so getCode() is always 0.
    protected int $statusCode;

    public function __construct(
        string|array $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        array $errorBody = []
    ) {
        $message = is_array($message) ? implode(', ', $message) : $message;
        parent::__construct($message, $code, $previous);
        $this->errorBody = $errorBody;
        $this->statusCode = $code;
    }

    public function getErrorBody(): array
    {
        return $this->errorBody;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function isGatewayFailure(): bool
    {
        return $this->statusCode === 0 || $this->statusCode >= 500;
    }

    public function getReason(): ?string
    {
        $reason = $this->getBodySection('errorInformation')['reason'] ?? $this->getBodyValue('reason');

        return $reason === self::INVALID_DATA_REASON && $this->onlyCardFieldsAreInvalid()
            ? self::INVALID_CARD_REASON
            : $reason;
    }

    public function getGatewayMessage(): ?string
    {
        return $this->getBodySection('errorInformation')['message'] ?? $this->getBodyValue('message');
    }

    public function getProcessorResponseCode(): ?string
    {
        return $this->getBodySection('processorInformation')['responseCode'] ?? null;
    }

    public function getResponseInsight(): ?string
    {
        return $this->getBodySection('paymentInsightsInformation')['responseInsights']['category'] ?? null;
    }

    public function toPaymentFailure(): PaymentFailure
    {
        return new PaymentFailure(
            code: $this->getReason() ?? class_basename($this),
            message: $this->getGatewayMessage() ?? $this->getMessage(),
            processorResponseCode: $this->getProcessorResponseCode(),
            responseInsight: $this->getResponseInsight(),
        );
    }

    public function getUserMessage(): string
    {
        return ShopperMessageResolver::forThrowable($this);
    }

    private function getBodySection(string $key): array
    {
        $data = $this->errorBody['data'] ?? $this->errorBody;

        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    private function onlyCardFieldsAreInvalid(): bool
    {
        $details = $this->errorBody['data']['details'] ?? null;

        if (! is_array($details) || $details === []) {
            return false;
        }

        foreach ($details as $detail) {
            $field = is_array($detail) ? $detail['field'] ?? null : null;

            if (! is_string($field) || ! str_starts_with($field, self::CARD_FIELD_PREFIX)) {
                return false;
            }
        }

        return true;
    }

    private function getBodyValue(string $key): ?string
    {
        $data = $this->errorBody['data'] ?? null;

        return is_array($data) && is_string($data[$key] ?? null) ? $data[$key] : null;
    }
}
