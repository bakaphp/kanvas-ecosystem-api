<?php

declare(strict_types=1);

namespace App\Console\Commands\Souk;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Shipping\Tiers\Actions\SeedShippingTiersAction;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class SeedShippingTiersCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:souk-seed-shipping-tiers {app_id} {company_id}';

    protected $description = 'Create the Standard and Express shipping tiers for a company, leaving the ones that exist untouched';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $company = Companies::getById((int) $this->argument('company_id'));

        $tiers = new SeedShippingTiersAction($app, $company)->execute();

        $this->table(
            ['Code', 'Name', 'Position'],
            array_map(fn (ShippingTier $tier): array => [$tier->code, $tier->name, $tier->position], $tiers)
        );

        return self::SUCCESS;
    }
}
