<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries\Payments;

use Kanvas\Souk\Payments\Models\PaymentLogs;

class PaymentLogThreeDsResolver
{
    public function __invoke(PaymentLogs $log): ?array
    {
        $threeDs = $log->metadata['three_ds'] ?? null;

        return is_array($threeDs) ? $threeDs : null;
    }
}
