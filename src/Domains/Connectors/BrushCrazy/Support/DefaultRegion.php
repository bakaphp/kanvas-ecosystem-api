<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BrushCrazy\Support;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Inventory\Regions\Models\Regions;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use RuntimeException;

/**
 * A company the import (or the setup) created never went through user onboarding, so it may have
 * no inventory defaults yet. Souk needs a region on every order and an integration is activated per
 * company and region; the stock Inventory setup creates them (region, warehouse, channel, ...) and
 * is idempotent.
 */
final class DefaultRegion
{
    public static function for(AppInterface $app, UserInterface $user, Companies $company): Regions
    {
        $region = Regions::getDefault($company, $app);

        if ($region === null) {
            new InventorySetup($app, $user, $company)->run();
            $region = Regions::getDefault($company, $app);
        }

        if (! $region instanceof Regions) {
            throw new RuntimeException("Company {$company->getId()} has no default inventory region.");
        }

        return $region;
    }
}
