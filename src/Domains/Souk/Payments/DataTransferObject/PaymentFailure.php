<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\DataTransferObject;

use Throwable;

class PaymentFailure
{
    public function __construct(
        public readonly ?string $code = null,
        public readonly ?string $message = null,
        public readonly ?string $processorResponseCode = null,
        public readonly ?string $responseInsight = null,
    ) {
    }

    public static function fromThrowable(Throwable $e, ?string $message = null): self
    {
        return new self(code: class_basename($e), message: $message ?? $e->getMessage());
    }
}
