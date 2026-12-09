<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Azul\Exceptions;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Throwable;

class AzulException extends ValidationException
{
    protected array $errorBody;

    public function __construct(string|array $message = '', int $code = 0, ?Throwable $previous = null, array $errorBody = [])
    {
        $message = is_array($message) ? implode(', ', $message) : $message;
        parent::__construct($message, $code, $previous);
        $this->errorBody = $errorBody;
    }

    public function getErrorBody(): array
    {
        return $this->errorBody;
    }

    public function toPaymentFailure(): PaymentFailure
    {
        $code = $this->bodyValue('ResponseCode') ?? $this->bodyValue('ResponseMessage');
        $iso = $this->bodyValue('IsoCode');

        return new PaymentFailure(
            code: $code === null ? null : mb_substr($code, 0, 50),
            message: $this->bodyValue('ErrorDescription') ?? Str::trimToNull($this->getMessage()),
            processorResponseCode: $iso === null ? null : mb_substr($iso, 0, 10),
        );
    }

    private function bodyValue(string $key): ?string
    {
        return Str::trimmedScalarOrNull($this->errorBody[$key] ?? null);
    }
}
