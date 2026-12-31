<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use RuntimeException;

/** One-time rollout, deliberately not part of the default database seed. */
final class ShepardToyotaVinVerificationSeeder extends Seeder
{
    public function run(): void
    {
        $company = Companies::notDeleted()->where('name', 'Shepard Toyota')->sole();
        if ($company->name !== 'Shepard Toyota' || ! $company->get(ConfigurationEnum::COMPANY->value)) {
            throw new RuntimeException('Expected Shepard Toyota with an active VinSolutions dealer setting.');
        }

        $company->set(ConfigurationEnum::VERIFY_CREDIT_APP_SYNC->value, '1');
    }
}
