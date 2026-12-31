<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Throwable;

/** One-time rollout, deliberately not part of the default database seed. */
final class VinSolutionsCreditAppVerificationSeeder extends Seeder
{
    public function run(): void
    {
        $enabled = $alreadySet = $optedOut = $failed = 0;
        $dealerKey = ConfigurationEnum::COMPANY->value;
        $verificationKey = ConfigurationEnum::VERIFY_CREDIT_APP_SYNC->value;
        $companies = Companies::getByCustomFieldBuilder($dealerKey, value: null)
            ->select('companies.id')
            ->lazyById(100, 'companies.id', 'id');

        foreach ($companies as $company) {
            try {
                if (! $company->get($dealerKey)) {
                    continue;
                }

                $setting = $company->get($verificationKey);
                if ($setting === null) {
                    $company->set($verificationKey, '1');
                    $enabled++;
                } elseif (filter_var($setting, FILTER_VALIDATE_BOOLEAN)) {
                    $alreadySet++;
                } else {
                    $optedOut++;
                }
            } catch (Throwable $exception) {
                $failed++;
                $this->command?->warn("Company {$company->id} failed: " . $exception::class);
            }
        }

        $this->command?->info(
            "Enabled: {$enabled}, skipped (already set): {$alreadySet}, "
            . "skipped (opted out): {$optedOut}, failed: {$failed}"
        );
    }
}
