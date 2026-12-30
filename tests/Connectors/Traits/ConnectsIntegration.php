<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use Kanvas\Companies\Models\Companies;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Models\Integrations;

trait ConnectsIntegration
{
    protected function connectIntegration(
        Companies $company,
        Regions $region,
        IntegrationsEnum $integration,
        string $handler
    ): IntegrationsCompany {
        $row = Integrations::firstOrCreate(
            ['name' => $integration->value, 'apps_id' => 0],
            ['handler' => $handler]
        );

        $link = IntegrationsCompany::create([
            'companies_id' => $company->getId(),
            'integrations_id' => $row->getId(),
            'status_id' => Status::where('slug', StatusEnum::ACTIVE->value)->where('apps_id', 0)->firstOrFail()->getId(),
            'region_id' => $region->getId(),
        ]);
        $link->is_active = 1;
        $link->is_deleted = 0;
        $link->saveQuietly();

        return $link;
    }
}
