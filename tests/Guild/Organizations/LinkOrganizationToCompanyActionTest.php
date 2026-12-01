<?php

declare(strict_types=1);

namespace Tests\Guild\Organizations;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Actions\LinkOrganizationToCompanyAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Tests\TestCase;

/**
 * An organization that is also a company on the platform says which one, so a flow that starts from either
 * reaches the other without matching names or an ERP id.
 */
class LinkOrganizationToCompanyActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm'];

    private Apps $kanvasApp;
    private Companies $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->owner = auth()->user()->getCurrentCompany();
    }

    public function testAnOrganizationIsLinkedAndFoundFromItsCompany(): void
    {
        $client = $this->company();
        $organization = new LinkOrganizationToCompanyAction($this->organization('Art Supply Depo'), $client)->execute();

        $this->assertSame($client->getId(), $organization->fresh()->linkedCompany?->getId());
        $this->assertSame($organization->getId(), Organization::forLinkedCompany($this->kanvasApp, $this->owner, $client)?->getId());
    }

    public function testACompanyIsOneOrganizationPerOwner(): void
    {
        $client = $this->company();
        new LinkOrganizationToCompanyAction($this->organization('Art Supply Depo'), $client)->execute();

        $this->expectException(ValidationException::class);
        new LinkOrganizationToCompanyAction($this->organization('Art Supply Depo (dup)'), $client)->execute();
    }

    public function testTheOwnersOwnCompanyCannotBeLinked(): void
    {
        $this->expectException(ValidationException::class);
        new LinkOrganizationToCompanyAction($this->organization('Ourselves'), $this->owner)->execute();
    }

    public function testNullUnlinks(): void
    {
        $organization = new LinkOrganizationToCompanyAction($this->organization('Art Supply Depo'), $this->company())->execute();

        new LinkOrganizationToCompanyAction($organization, null)->execute();

        $this->assertNull($organization->fresh()->linked_companies_id);
    }

    private function organization(string $name): Organization
    {
        /** @var Organization $organization */
        $organization = Organization::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->owner->getId(),
            'users_id' => auth()->id(),
            'name' => $name . ' ' . uniqid(),
        ]);

        return $organization;
    }

    private function company(): Companies
    {
        return Companies::factory()->create(['users_id' => auth()->id(), 'is_active' => 1]);
    }
}
