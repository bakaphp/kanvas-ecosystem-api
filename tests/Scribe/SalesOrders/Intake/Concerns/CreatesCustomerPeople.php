<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Organizations\Models\Organization;

trait CreatesCustomerPeople
{
    /**
     * A customer with no email and no portal company: only its people can name it.
     */
    protected function customerOrganization(Companies $company, string $name): Organization
    {
        return Organization::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'users_id' => auth()->id(),
            'name' => $name . ' ' . uniqid(),
        ]);
    }

    protected function buyerEmail(): string
    {
        return 'buyer-' . uniqid() . '@shop.test';
    }

    /**
     * The person's company is given apart from the organization's: the link between them carries no tenant.
     */
    protected function personOf(Organization $organization, Companies $company, string $email): People
    {
        /** @var People $person */
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create();
        $person->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::EMAIL->value,
            'value' => $email,
            'weight' => 0,
        ]);
        $organization->addPeople($person);

        return $person;
    }
}
