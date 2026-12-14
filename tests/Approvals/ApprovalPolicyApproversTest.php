<?php

declare(strict_types=1);

namespace Tests\Approvals;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Approvals\Actions\SaveApprovalPolicyAction;
use Kanvas\Approvals\Enums\ApprovalTriggerEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Apps\Models\Apps;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Tests\Approvals\Fixtures\ApprovableOrganization;
use Tests\TestCase;

/**
 * An admin names the people a policy falls back to from the UI: the list is read back as users, and only people
 * of the company can be named.
 */
final class ApprovalPolicyApproversTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence'];

    private const string SET_APPROVERS = '
        mutation($id: ID!, $users: [ID!]!) {
            setApprovalPolicyApprovers(id: $id, users_id: $users) {
                id
                fallback_resolver
                fallback_approvers { id }
            }
        }';

    public function test_an_admin_names_the_fallback_approvers_and_reads_them_back(): void
    {
        $policy = $this->policy();

        $this->graphQL(self::SET_APPROVERS, ['id' => $policy->getId(), 'users' => [$this->owner()->getId()]])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.setApprovalPolicyApprovers.fallback_resolver', 'explicit_users')
            ->assertJsonPath(
                'data.setApprovalPolicyApprovers.fallback_approvers.0.id',
                (string) $this->owner()->getId()
            );

        $this->graphQL('
            query($id: Mixed!) {
                approvalPolicies(where: { column: ID, operator: EQ, value: $id }) {
                    data { approval_type fallback_approvers { id } }
                }
            }', ['id' => $policy->getId()])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.approvalPolicies.data.0.fallback_approvers.0.id', (string) $this->owner()->getId());

        $this->assertSame(['users_id' => [$this->owner()->getId()]], $policy->refresh()->fallback_config);
    }

    public function test_someone_outside_the_company_or_an_empty_list_is_refused(): void
    {
        $policy = $this->policy();
        $stranger = Users::factory()->create(['email' => 'approver-stranger-' . uniqid() . '@example.test']);

        foreach ([[$stranger->getId()], []] as $users) {
            $response = $this->graphQL(self::SET_APPROVERS, ['id' => $policy->getId(), 'users' => $users]);
            $errors = $response->json('errors');
            $this->assertNotEmpty($errors, json_encode($users));
        }

        $this->assertSame('company_owner', $policy->refresh()->fallback_resolver, 'nothing was changed');
    }

    private function policy(): ApprovalPolicy
    {
        $systemModule = SystemModules::firstOrCreate([
            'model_name' => ApprovableOrganization::class,
            'apps_id' => app(Apps::class)->getId(),
        ], [
            'name' => 'Approvable Organization',
            'slug' => 'approvable-organization',
        ]);

        return new SaveApprovalPolicyAction(
            new ApprovalPolicy([
                'apps_id' => app(Apps::class)->getId(),
                'companies_id' => $this->owner()->getCurrentCompany()->getId(),
            ]),
            [
                'system_modules_id' => $systemModule->getId(),
                'approval_type' => 'approve_approvers_test',
                'steps' => [['step' => 1, 'resolver' => 'organization_approver', 'required_approvals' => 1]],
                'trigger' => ApprovalTriggerEnum::MANUAL,
                'fallback_resolver' => 'company_owner',
                'notify' => 'all',
            ],
            $this->owner(),
        )->execute();
    }

    private function owner(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }
}
