<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ChromeData\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Connectors\ChromeData\Enums\ConfigurationEnum;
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
    public static function forVin(AppInterface $app, CompanyInterface $company, string $vin): array
    {
        if ($vin === '' || empty($company->get(ConfigurationEnum::ACCOUNT_NUMBER->value))) {
            return [];
        }

        try {
            return new VehicleService($app, $company)->getVehicleInfoByVin($vin)?->equipment ?? [];
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }
}
