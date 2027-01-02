<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors;

use Illuminate\Console\Command;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Throwable;

final class EnableVinSolutionsCreditAppVerificationCommand extends Command
{
    protected $signature = 'vinsolutions:enable-credit-app-verification {--company=}';
    protected $description = 'Opt one configured dealer into Credit App read-back if no preference exists';

    public function handle(): int
    {
        $options = ['options' => ['min_range' => 1]];
        $id = filter_var($this->option('company'), FILTER_VALIDATE_INT, $options);
        if (! $id) {
            $this->error('A single positive company ID is required.');

            return self::INVALID;
        }

        try {
            $company = Companies::query()->notDeleted()->find($id);
            $dealer = $company?->get(ConfigurationEnum::COMPANY->value);
            if (! filter_var($dealer, FILTER_VALIDATE_INT, $options)) {
                $this->error('No eligible dealer. Enabled: 0');

                return self::FAILURE;
            }
            $key = ConfigurationEnum::VERIFY_CREDIT_APP_SYNC->value;
            if ($company->get($key) !== null) {
                $this->info('Enabled: 0, existing preference preserved: 1');

                return self::SUCCESS;
            }
            if (! $company->set($key, '1')) {
                $this->error('Rollout failed: 1');

                return self::FAILURE;
            }
            $this->info('Enabled: 1');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Rollout failed: 1');

            return self::FAILURE;
        }
    }
}
