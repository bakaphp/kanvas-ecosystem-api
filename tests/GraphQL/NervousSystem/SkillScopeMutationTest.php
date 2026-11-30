<?php

declare(strict_types=1);

namespace Tests\GraphQL\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\NervousSystem\Capability\Actions\CreateSkillAction;
use Kanvas\NervousSystem\Capability\Approvals\SkillProposalPolicyService;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\ActsAsAppOwner;

final class SkillScopeMutationTest extends TestCase
{
    use ActsAsAppOwner;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence'];

    public function testASkillIsTheCallersCompanysByDefault(): void
    {
        $user = $this->actingAsNonOwner();

        $skill = $this->create(['name' => $this->uniqueName()])
            ->assertGraphQLErrorFree()
            ->json('data.createNervousSystemSkill');

        $this->assertSame((string) $user->getCurrentCompany()->getId(), (string) $skill['company']['id']);
    }

    public function testACompanyAdminCannotCreateAnAppWideSkill(): void
    {
        $this->actingAsNonOwner();

        $this->create(['name' => $this->uniqueName(), 'scope' => 'APP'])
            ->assertGraphQLErrorMessage('Only the app owner can write an app-wide skill.');
    }

    public function testTheAppOwnerCanCreateAnAppWideSkill(): void
    {
        $this->actingAsAppOwner();

        $skill = $this->create(['name' => $this->uniqueName(), 'scope' => 'APP'])
            ->assertGraphQLErrorFree()
            ->json('data.createNervousSystemSkill');

        $this->assertNull($skill['company']);
    }

    public function testACompanyAdminCannotEditAnAppWideSkill(): void
    {
        $skill = $this->skill(null);
        $this->actingAsNonOwner();

        $this->update($skill, ['description' => 'Rewritten.'])
            ->assertGraphQLErrorMessage('Only the app owner can write an app-wide skill.');
        $this->assertSame('A test skill.', $skill->refresh()->description);
    }

    public function testTheAppOwnerCanEditAnAppWideSkill(): void
    {
        $skill = $this->skill(null);
        $this->actingAsAppOwner();

        $this->update($skill, ['description' => 'Rewritten.'])->assertGraphQLErrorFree();

        $this->assertSame('Rewritten.', $skill->refresh()->description);
    }

    public function testACompanyAdminCannotEditAnotherCompanysSkill(): void
    {
        $theirs = $this->skill(Companies::factory()->create());
        $this->actingAsNonOwner();

        $this->assertNotEmpty($this->update($theirs, ['description' => 'Rewritten.'])->json('errors'));
        $this->assertSame('A test skill.', $theirs->refresh()->description);
    }

    public function testTheListShowsAppWideAndOwnCompanySkillsOnly(): void
    {
        $user = $this->actingAsNonOwner();
        $appWide = $this->skill(null);
        $mine = $this->skill($user->getCurrentCompany());
        $theirs = $this->skill(Companies::factory()->create());

        $ids = array_column(
            $this->graphQL('{ nervousSystemSkills(first: 100, orderBy: [{ column: ID, order: DESC }]) { data { id } } }')
                ->assertGraphQLErrorFree()
                ->json('data.nervousSystemSkills.data'),
            'id'
        );

        $this->assertContains((string) $appWide->id, $ids);
        $this->assertContains((string) $mine->id, $ids);
        $this->assertNotContains((string) $theirs->id, $ids);
    }

    public function testSkillToolsCanBeWrittenAndReadThroughGraphQL(): void
    {
        $user = $this->actingAsNonOwner();
        $tool = $this->createTool();

        $created = $this->create([
            'name' => $this->uniqueName(),
            'tools' => [$tool->name],
        ])
            ->assertGraphQLErrorFree()
            ->json('data.createNervousSystemSkill');

        $this->assertSame([$tool->name], $created['tools']);

        $skill = Skill::query()->findOrFail((int) $created['id']);
        $updated = $this->update($skill, ['tools' => []])
            ->assertGraphQLErrorFree()
            ->json('data.updateNervousSystemSkill');

        $this->assertSame([], $updated['tools']);
        $this->assertSame($user->getCurrentCompany()->getId(), (int) $skill->companies_id);
    }

    public function testAnInactiveSkillIsListedOnlyWhenAskedFor(): void
    {
        $user = $this->actingAsNonOwner();
        $active = $this->skill($user->getCurrentCompany());
        $inactive = $this->skill($user->getCurrentCompany());
        $inactive->is_active = false;
        $inactive->saveOrFail();

        $this->assertSame([(string) $active->id], $this->listedAmong([$active, $inactive], ''));
        $this->assertSame([(string) $inactive->id], $this->listedAmong([$active, $inactive], 'is_active: false, '));
    }

    public function testASkillProposalShowsItsSkillInTheApprovalsList(): void
    {
        $skill = $this->skill(auth()->user()->getCurrentCompany());
        SkillProposalPolicyService::ensureFor($skill);
        $request = $skill->requestApproval(
            SkillProposalPolicyService::APPROVAL_TYPE,
            payload: ['kind' => 'revision'],
            requestedBy: auth()->user(),
        );

        $record = $this->graphQL('
            query ($id: Mixed!) {
                approvalRequests(where: { column: ID, operator: EQ, value: $id }) {
                    data { entityRecord { ... on NervousSystemSkill { id name } } }
                }
            }
        ', ['id' => $request->getId()])
            ->assertGraphQLErrorFree()
            ->json('data.approvalRequests.data.0.entityRecord');

        $this->assertSame(['id' => (string) $skill->id, 'name' => $skill->name], $record);
    }

    /**
     * @param list<Skill> $skills
     * @return list<string> ids of those skills the list returned
     */
    private function listedAmong(array $skills, string $filter): array
    {
        $query = '{ nervousSystemSkills(' . $filter . 'first: 100, orderBy: [{ column: ID, order: DESC }]) { data { id } } }';
        $listed = array_column(
            $this->graphQL($query)->assertGraphQLErrorFree()->json('data.nervousSystemSkills.data'),
            'id'
        );
        $wanted = array_map(fn (Skill $skill): string => (string) $skill->id, $skills);

        return array_values(array_intersect($wanted, $listed));
    }

    private function actingAsNonOwner(): Users
    {
        $user = $this->createUser();
        $this->assertFalse($user->isOwnerOf(app(Apps::class)));
        $this->actingAs($user, 'api');

        return $user;
    }

    private function uniqueName(): string
    {
        return 'skill-' . uniqid();
    }

    private function skill(?Companies $company): Skill
    {
        return new CreateSkillAction(new SkillData(
            app: app(Apps::class),
            name: $this->uniqueName(),
            frameworks: ['neuron', 'laravel'],
            description: 'A test skill.',
            definition: ['instructions' => 'Do the thing.'],
            company: $company,
        ))->execute();
    }

    private function createTool(): Tool
    {
        return Tool::create([
            'apps_id' => app(Apps::class)->getId(),
            'name' => 'graphql-skill-tool-' . uniqid(),
            'description' => 'A test tool.',
            'tool_type' => 'system',
            'frameworks' => ['neuron'],
            'version' => '1.0.0',
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function create(array $input): TestResponse
    {
        return $this->graphQL(
            'mutation ($input: CreateNervousSystemSkillInput!) {
                createNervousSystemSkill(input: $input) { id company { id } tools }
            }',
            ['input' => $input + [
                'frameworks' => ['neuron', 'laravel'],
                'description' => 'A test skill.',
                'definition' => ['instructions' => 'Do the thing.'],
            ]],
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function update(Skill $skill, array $input): TestResponse
    {
        return $this->graphQL(
            'mutation ($id: ID!, $input: UpdateNervousSystemSkillInput!) {
                updateNervousSystemSkill(id: $id, input: $input) { id tools }
            }',
            ['id' => $skill->id, 'input' => $input + ['name' => $skill->name, 'frameworks' => $skill->frameworks]],
        );
    }
}
