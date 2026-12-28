<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Approvals\Actions\SaveApprovalPolicyAction;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Actions\SwitchCompanyBranchAction;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;

class SettingsAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social', 'inventory', 'event', 'workflow'];

    private Users $owner;
    private Companies $company;
    private string $name;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->userWithRole(RolesEnums::USER);
        $this->company = $this->owner->getCurrentCompany();
        $this->name = 'setting_' . uniqid();
        $this->company->set($this->name, 'kept');
        $this->owner->set($this->name, 'kept');
    }

    protected function tearDown(): void
    {
        $this->company->del($this->name);
        $this->owner->del($this->name);

        parent::tearDown();
    }

    #[TestWith([RolesEnums::USER])]
    #[TestWith(['Rep'])]
    #[TestWith(['BDCManager'])]
    public function testAMemberDoesNotChangeTheCompanySettings(RolesEnums|string $role): void
    {
        $this->actingAs($this->member($role), 'api');
        $this->assertCompanySettingsRefused();
    }

    #[TestWith([RolesEnums::MANAGER])]
    #[TestWith([RolesEnums::MANAGER_SINGULAR])]
    public function testAManagerOfAnotherCompanyIsRefused(RolesEnums $role): void
    {
        $this->actingAs($this->userWithRole($role), 'api');
        $this->assertCompanySettingsRefused();
    }

    public function testCompanySettingsRequireLogin(): void
    {
        Auth::forgetGuards();
        $this->assertCompanySettingsRefused();
    }

    private function assertCompanySettingsRefused(): void
    {
        $this->assertRefused($this->setField($this->company));
        $this->assertSame('kept', $this->company->get($this->name));
        $this->assertRefused($this->deleteField($this->company));
        $this->assertSame('kept', $this->company->get($this->name));
        $this->assertRefused($this->updateCompany($this->customField('changed')));
        $this->assertSame('kept', $this->company->get($this->name));
    }

    public function testAMemberStillReadsTheCompanySettingsAndUpdatesTheRest(): void
    {
        $this->actingAs($this->member(RolesEnums::USER), 'api');

        $this->assertSame('kept', $this->readField($this->company));
        $this->updateCompany(['phone' => '8095550100'])->assertGraphQLErrorFree();
    }

    #[TestWith([null], 'owner')]
    #[TestWith([RolesEnums::ADMIN])]
    #[TestWith([RolesEnums::MANAGER])]
    #[TestWith([RolesEnums::MANAGER_SINGULAR])]
    public function testCompanySettingsWritersCanChangeAnyKey(?RolesEnums $role): void
    {
        $this->actingAs($role === null ? $this->owner : $this->member($role), 'api');

        $this->assertManages($this->company);

        $this->updateCompany($this->customField('again'))->assertGraphQLErrorFree();
        $this->assertSame('again', $this->company->get($this->name));
    }

    #[TestWith([RolesEnums::MANAGER])]
    #[TestWith([RolesEnums::MANAGER_SINGULAR])]
    public function testAManagerCannotChangeApprovalPolicies(RolesEnums $role): void
    {
        $manager = $this->member($role);
        $policy = new ApprovalPolicy();
        $policy->setRelation('company', $this->company);

        $this->expectException(AuthorizationException::class);
        new SaveApprovalPolicyAction($policy, ['name' => 'changed'], $manager)->execute();
    }

    #[TestWith([RolesEnums::USER])]
    #[TestWith([RolesEnums::MANAGER])]
    #[TestWith([RolesEnums::MANAGER_SINGULAR])]
    public function testAMemberDoesNotChangeTheSettingsOfAnotherUser(RolesEnums $role): void
    {
        $this->actingAs($this->member($role), 'api');

        $this->assertRefused($this->setField($this->owner));
        $this->assertRefused($this->deleteField($this->owner));
        $this->assertSame('kept', $this->owner->get($this->name));
        $this->assertSame('kept', $this->readField($this->owner));
    }

    #[DataProvider('authorityProvider')]
    public function testAUserAndAnAdminChangeTheUserSettings(bool $isTheUser): void
    {
        $this->actingAs($isTheUser ? $this->owner : $this->member(RolesEnums::ADMIN), 'api');

        $this->assertManages($this->owner);
    }

    public function testOnlyAnAppOwnerChangesTheSettingsOfAnAppOwner(): void
    {
        $appOwner = $this->member(RolesEnums::OWNER);
        $appOwner->set($this->name, 'kept');

        $this->actingAs($this->member(RolesEnums::ADMIN), 'api');
        $this->assertRefused($this->setField($appOwner));
        $this->assertRefused($this->deleteField($appOwner));
        $this->assertSame('kept', $appOwner->get($this->name));

        $this->actingAs($this->member(RolesEnums::OWNER), 'api');
        $this->assertManages($appOwner);
    }

    public static function authorityProvider(): array
    {
        return ['owner' => [true], 'admin' => [false]];
    }

    public function testAnAdminOfAnotherCompanyIsRefused(): void
    {
        $this->actingAs($this->userWithRole(RolesEnums::ADMIN), 'api');

        $this->assertRefused($this->setField($this->company));
        $this->assertRefused($this->setField($this->owner));
        $this->assertSame('kept', $this->company->get($this->name));
        $this->assertSame('kept', $this->owner->get($this->name));
    }

    private function assertManages(Companies|Users $entity): void
    {
        $this->setField($entity)->assertJsonPath('data.setCustomField', true);
        $this->assertSame('changed', $entity->get($this->name));

        $this->deleteField($entity)->assertJsonPath('data.deleteCustomField', true);
        $this->assertNull($entity->get($this->name));
    }

    /**
     * Works in the company: a user is looked up in the current company of whoever asks.
     */
    private function member(RolesEnums|string $role): Users
    {
        $user = $this->userWithRole($role);
        $branch = $this->company->defaultBranch;
        $this->company->associateUser($user, 1, $branch);
        new SwitchCompanyBranchAction($user, $branch->getId())->execute();
        $this->assertSame($this->company->getId(), $user->getCurrentCompany()->getId());

        return $user;
    }

    private function userWithRole(RolesEnums|string $role): Users
    {
        $user = $this->createUser();
        $roleName = $role instanceof RolesEnums ? $role->value : $role;
        Bouncer::sync($user)->roles([]);
        Bouncer::assign($roleName)->to($user);
        Bouncer::refreshFor($user);
        $this->assertTrue($user->isAn($roleName), $roleName);

        return $user;
    }

    private function setField(Model $entity): TestResponse
    {
        return $this->graphQL(
            'mutation($input: CustomFieldInput!) { setCustomField(input: $input) }',
            ['input' => $this->target($entity) + ['data' => 'changed']]
        );
    }

    private function deleteField(Model $entity): TestResponse
    {
        return $this->graphQL(
            'mutation($input: CustomFieldInput!) { deleteCustomField(input: $input) }',
            ['input' => $this->target($entity)]
        );
    }

    private function readField(Model $entity): mixed
    {
        return $this->graphQL(
            'query($name: String!, $system_module_uuid: String!, $entity_id: String!) {
                customField(name: $name, system_module_uuid: $system_module_uuid, entity_id: $entity_id)
            }',
            $this->target($entity)
        )->json('data.customField');
    }

    private function updateCompany(array $input): TestResponse
    {
        return $this->graphQL(
            'mutation($id: ID!, $input: CompanyInput) { updateCompany(id: $id, input: $input) { id } }',
            ['id' => $this->company->getId(), 'input' => $input + ['name' => $this->company->name]]
        );
    }

    private function customField(string $value): array
    {
        return ['custom_fields' => [['name' => $this->name, 'data' => $value]]];
    }

    private function target(Model $entity): array
    {
        return ['name' => $this->name, 'system_module_uuid' => $entity::class, 'entity_id' => $entity->uuid];
    }

    private function assertRefused(TestResponse $response): void
    {
        // A resolver error has a path. A query the schema rejects has none, and proves nothing.
        $this->assertNotNull($response->json('errors.0.path'), $response->getContent());
    }
}
