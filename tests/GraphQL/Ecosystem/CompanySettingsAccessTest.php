<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;

class CompanySettingsAccessTest extends TestCase
{
    private Users $owner;
    private Companies $company;
    private string $private;
    private string $public;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->userWithRole(RolesEnums::USER);
        $this->company = $this->owner->getCurrentCompany();
        $this->private = 'private_' . uniqid();
        $this->public = 'public_' . uniqid();
        $this->company->set($this->private, 'kept');
        $this->company->set($this->public, 'shown', 1);
    }

    protected function tearDown(): void
    {
        $this->company->del($this->private);
        $this->company->del($this->public);

        parent::tearDown();
    }

    public function testAMemberDoesNotChangeTheSettings(): void
    {
        $this->actingAs($this->member(RolesEnums::USER), 'api');

        $this->assertRefused($this->mutateField('setCustomField', 'changed'));
        $this->assertRefused($this->mutateField('deleteCustomField'));
        $this->assertRefused($this->updateCompany($this->customField('changed')));

        $this->assertSame('kept', $this->company->get($this->private));
    }

    public function testAMemberStillUpdatesTheCompanyWithoutSettings(): void
    {
        $this->actingAs($this->member(RolesEnums::USER), 'api');

        $this->updateCompany(['phone' => '8095550100'])->assertGraphQLErrorFree();
    }

    public function testAMemberReadsOnlyThePublicSettings(): void
    {
        $this->actingAs($this->member(RolesEnums::USER), 'api');

        $this->assertNull($this->queryField($this->private)->assertGraphQLErrorFree()->json('data.customField'));
        $this->assertSame('shown', $this->queryField($this->public)->json('data.customField'));
        $this->assertNull($this->mutateField('getCustomField')->assertGraphQLErrorFree()->json('data.getCustomField'));

        $lists = [
            $this->queryFields()->json('data.customFields'),
            $this->mutateField('getAllCustomField')->json('data.getAllCustomField'),
        ];

        foreach ($lists as $fields) {
            $this->assertArrayHasKey($this->public, $fields);
            $this->assertArrayNotHasKey($this->private, $fields);
        }
    }

    #[DataProvider('authorityProvider')]
    public function testTheOwnerAndAnAdminManageTheSettings(bool $isOwner): void
    {
        $this->actingAs($isOwner ? $this->owner : $this->member(RolesEnums::ADMIN), 'api');

        $this->assertSame('kept', $this->queryField($this->private)->json('data.customField'));
        $this->assertArrayHasKey($this->private, $this->queryFields()->json('data.customFields'));

        $this->mutateField('setCustomField', 'changed')->assertJsonPath('data.setCustomField', true);
        $this->assertSame('changed', $this->company->get($this->private));

        $this->updateCompany($this->customField('again'))->assertGraphQLErrorFree();
        $this->assertSame('again', $this->company->get($this->private));

        $this->mutateField('deleteCustomField')->assertJsonPath('data.deleteCustomField', true);
        $this->assertNull($this->company->get($this->private));
    }

    public static function authorityProvider(): array
    {
        return ['owner' => [true], 'admin' => [false]];
    }

    public function testAnAdminOfAnotherCompanyIsRefused(): void
    {
        $this->actingAs($this->userWithRole(RolesEnums::ADMIN), 'api');

        $this->assertRefused($this->mutateField('setCustomField', 'changed'));
        $this->assertRefused($this->queryField($this->private));
        $this->assertSame('kept', $this->company->get($this->private));
    }

    private function member(RolesEnums $role): Users
    {
        $user = $this->userWithRole($role);
        $this->company->associateUser(
            $user,
            1,
            $this->company->defaultBranch
        );

        return $user;
    }

    private function userWithRole(RolesEnums $role): Users
    {
        $user = $this->createUser();
        Bouncer::sync($user)->roles([$role->value]);
        Bouncer::refreshFor($user);

        return $user;
    }

    private function mutateField(string $mutation, mixed $data = null): TestResponse
    {
        return $this->graphQL('mutation($input: CustomFieldInput!) { ' . $mutation . '(input: $input) }', [
            'input' => $this->target($this->private) + ['data' => $data],
        ]);
    }

    private function queryField(string $name): TestResponse
    {
        return $this->graphQL(
            'query($name: String!, $system_module_uuid: String!, $entity_id: String!) {
                customField(name: $name, system_module_uuid: $system_module_uuid, entity_id: $entity_id)
            }',
            $this->target($name)
        );
    }

    private function queryFields(): TestResponse
    {
        return $this->graphQL(
            'query($name: String!, $system_module_uuid: String!, $entity_id: String!) {
                customFields(name: $name, system_module_uuid: $system_module_uuid, entity_id: $entity_id)
            }',
            $this->target($this->private)
        );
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
        return ['custom_fields' => [['name' => $this->private, 'data' => $value]]];
    }

    private function target(string $name): array
    {
        return ['name' => $name, 'system_module_uuid' => Companies::class, 'entity_id' => $this->company->uuid];
    }

    private function assertRefused(TestResponse $response): void
    {
        // A resolver error has a path. A query the schema rejects has none, and proves nothing.
        $this->assertNotNull($response->json('errors.0.path'), $response->getContent());
    }
}
