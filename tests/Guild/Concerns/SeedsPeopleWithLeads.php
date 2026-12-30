<?php

declare(strict_types=1);

namespace Tests\Guild\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;

trait SeedsPeopleWithLeads
{
    protected function seedPeople(?int $companyId = null): People
    {
        $user = auth()->user();

        /** @var People $people */
        $people = PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($companyId ?? $user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();

        return $people;
    }

    protected function seedLead(People $people, string $statusName): Lead
    {
        $status = LeadStatus::create([
            'apps_id' => $people->apps_id,
            'companies_id' => $people->companies_id,
            'name' => $statusName,
            'is_default' => 0,
        ]);

        return Lead::factory()
            ->withUserId($people->users_id)
            ->withAppId($people->apps_id)
            ->withCompanyId($people->companies_id)
            ->withPeopleId($people->getId())
            ->create(['leads_status_id' => $status->getId()]);
    }
}
