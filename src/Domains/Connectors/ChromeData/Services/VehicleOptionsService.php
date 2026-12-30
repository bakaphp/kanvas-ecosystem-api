<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ChromeData\Services;

use Kanvas\Connectors\ChromeData\Enums\ConfigurationEnum;
use Kanvas\Inventory\Variants\Models\Variants;
use Throwable;

/**
 * The options a dealer's vehicle came with. The inventory feed carries none, so they are read off the
 * VIN. Best-effort: none when the dealer has no ChromeData or it does not answer.
 */
final class VehicleOptionsService
{
    /**
     * @return array<string, list<string>> by heading
     */
    public static function forVariant(Variants $variant): array
    {
        $vin = (string) $variant->sku;

        if ($vin === '') {
            return [];
        }

        $accountNumber = $variant->company->get(ConfigurationEnum::ACCOUNT_NUMBER->value)
            ?? $variant->app->get(ConfigurationEnum::ACCOUNT_NUMBER->value);
        if (empty($accountNumber)) {
            return [];
        }

        try {
            return new VehicleService($variant->app, $variant->company)->getVehicleInfoByVin($vin)?->equipment ?? [];
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }
}
