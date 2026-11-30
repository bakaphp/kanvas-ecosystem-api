<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\NervousSystem\Capability\Actions\CreateSkillAction;
use Kanvas\NervousSystem\Capability\Actions\GrantSkillToAgentAction;
use Kanvas\NervousSystem\Capability\Actions\RevokeSkillFromAgentAction;
use Kanvas\NervousSystem\Capability\Actions\UpdateSkillAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\NervousSystem\Capability\Services\AgentSkillService;
use Kanvas\NervousSystem\Capability\Services\CapabilityProvider;
use Mockery;
use Tests\TestCase;

final class AgentSkillsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    public function testASkillIsAppWideUnlessGivenACompany(): void
    {
        $this->assertSame(0, $this->createSkill()->companies_id);
        $this->assertSame($this->company()->getId(), $this->createSkill(company: $this->company())->companies_id);
    }

    public function testACompanySeesAppWideSkillsAndItsOwnButNotAnotherCompanys(): void
    {
        $appWide = $this->createSkill();
        $mine = $this->createSkill(company: $this->company());
        $theirs = $this->createSkill(company: $this->otherCompany());

        $visible = Skill::query()
            ->fromApp($this->app())
            ->fromCompanyOrGlobal($this->company())
            ->whereIn('id', [$appWide->id, $mine->id, $theirs->id])
            ->pluck('id')
            ->all();

        $this->assertEqualsCanonicalizing([$appWide->id, $mine->id], $visible);
    }

    public function testTheSameNameTwiceInOneScopeIsRefused(): void
    {
        $name = $this->uniqueName();
        $this->createSkill(name: $name);

        $this->expectException(ValidationException::class);

        $this->createSkill(name: $name);
    }

    public function testTheDatabaseRefusesALiveDuplicateEvenPastTheAction(): void
    {
        $skill = $this->createSkill();

        $this->expectException(UniqueConstraintViolationException::class);

        $copy = $skill->replicate(['uuid', 'agents_using_count']);
        $copy->saveOrFail();
    }

    public function testTheSameNameMayExistAppWideAndForACompanyAndAfterADelete(): void
    {
        $name = $this->uniqueName();
        $first = $this->createSkill(name: $name);
        $this->createSkill(name: $name, company: $this->company());

        $first->is_deleted = true;
        $first->saveOrFail();
        $second = $this->createSkill(name: $name);
        $second->is_deleted = true;
        $second->saveOrFail();

        $this->assertNotNull($this->createSkill(name: $name)->id);
    }

    public function testRenamingOntoAnExistingNameIsRefused(): void
    {
        $taken = $this->createSkill();
        $skill = $this->createSkill();

        $this->expectException(ValidationException::class);

        new UpdateSkillAction($skill, SkillData::forUpdate($skill, $this->app(), ['name' => $taken->name]))
            ->execute();
    }

    public function testANameMustBeASlug(): void
    {
        $this->expectException(ValidationException::class);

        $this->createSkill(name: 'Send A Quote!');
    }

    public function testADescriptionLongerThanTheDirectoryLineIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        $this->createSkill(description: str_repeat('a', Skill::MAX_DESCRIPTION_LENGTH + 1));
    }

    public function testASkillWithInstructionsNeedsADescription(): void
    {
        $this->expectException(ValidationException::class);

        $this->createSkill(description: '  ');
    }

    public function testInstructionsLongerThanTheBodyLimitAreRefused(): void
    {
        $this->expectException(ValidationException::class);

        $this->createSkill(instructions: str_repeat('a', Skill::MAX_INSTRUCTIONS_LENGTH + 1));
    }

    public function testABundledFileOverItsLimitIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        $this->createSkill(files: ['big.md' => str_repeat('a', Skill::MAX_FILE_LENGTH + 1)]);
    }

    public function testTooManyBundledFilesAreRefused(): void
    {
        $files = [];
        for ($i = 0; $i <= Skill::MAX_FILES; $i++) {
            $files["file-{$i}.md"] = 'x';
        }

        $this->expectException(ValidationException::class);

        $this->createSkill(files: $files);
    }

    public function testAPathThatClimbsOutOfTheSkillIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        $this->createSkill(files: ['../secrets.md' => 'x']);
    }

    public function testAPackageOverItsTotalLimitIsRefused(): void
    {
        $files = [];
        for ($i = 0; $i < 4; $i++) {
            $files["part-{$i}.md"] = str_repeat('a', Skill::MAX_FILE_LENGTH);
        }

        $this->expectException(ValidationException::class);

        $this->createSkill(files: $files);
    }

    public function testAnUpdateIsHeldToTheSameLimitsAsACreate(): void
    {
        $skill = $this->createSkill();

        $this->expectException(ValidationException::class);

        new UpdateSkillAction(
            $skill,
            SkillData::forUpdate($skill, $this->app(), [
                'definition' => ['instructions' => str_repeat('a', Skill::MAX_INSTRUCTIONS_LENGTH + 1)],
            ]),
        )->execute();
    }

    public function testAnotherCompanysSkillCannotBeGranted(): void
    {
        $theirs = $this->createSkill(company: $this->otherCompany());

        $this->expectException(ValidationException::class);

        new GrantSkillToAgentAction($this->createAgent(), $theirs)->execute();
    }

    public function testASkillMovedToAnotherCompanyAfterTheGrantStopsReachingTheAgent(): void
    {
        $agent = $this->createAgent();
        $skill = $this->createSkill(company: $this->company());
        new GrantSkillToAgentAction($agent, $skill)->execute();

        $skill->companies_id = $this->otherCompany()->getId();
        $skill->saveOrFail();

        $this->assertCount(0, new CapabilityProvider()->getActiveSkills($agent));
    }

    public function testTheThirteenthActiveGrantIsRefused(): void
    {
        $agent = $this->createAgent();
        for ($i = 0; $i < AgentSkill::MAX_ACTIVE_PER_AGENT; $i++) {
            new GrantSkillToAgentAction($agent, $this->createSkill())->execute();
        }

        $this->expectException(ValidationException::class);

        new GrantSkillToAgentAction($agent, $this->createSkill())->execute();
    }

    public function testRenewingAGrantAtTheLimitIsNotRefused(): void
    {
        $agent = $this->createAgent();
        $skills = [];
        for ($i = 0; $i < AgentSkill::MAX_ACTIVE_PER_AGENT; $i++) {
            $skills[] = $this->createSkill();
            new GrantSkillToAgentAction($agent, $skills[$i])->execute();
        }

        $renewed = new GrantSkillToAgentAction(
            agent: $agent,
            skill: $skills[0],
            expiresAt: Carbon::now()->addMonth(),
        )->execute();

        $this->assertNotNull($renewed->expires_at);
    }

    public function testRenewingAnExpiredGrantAtTheLimitIsRefused(): void
    {
        $agent = $this->createAgent();
        $expired = $this->createSkill();
        $grant = new GrantSkillToAgentAction($agent, $expired)->execute();
        $grant->expires_at = Carbon::now()->subMinute();
        $grant->saveOrFail();

        for ($i = 0; $i < AgentSkill::MAX_ACTIVE_PER_AGENT; $i++) {
            new GrantSkillToAgentAction($agent, $this->createSkill())->execute();
        }

        $this->expectException(ValidationException::class);

        new GrantSkillToAgentAction($agent, $expired)->execute();
    }

    public function testGrantAndRevokeCanBeRepeated(): void
    {
        $agent = $this->createAgent();
        $skill = $this->createSkill();

        for ($i = 0; $i < 3; $i++) {
            $grant = new GrantSkillToAgentAction($agent, $skill)->execute();
            new RevokeSkillFromAgentAction($grant)->execute();
        }
        new GrantSkillToAgentAction($agent, $skill)->execute();

        $live = AgentSkill::query()
            ->where('agent_id', $agent->getId())
            ->where('skill_id', $skill->getId())
            ->where('is_deleted', 0)
            ->count();
        $this->assertSame(1, $live);
    }

    public function testGrantingASkillEnablesItsDeclaredTools(): void
    {
        $agent = $this->createAgent();
        $tool = $this->createTool('Read People');
        $skill = $this->createSkill(tools: ['Read People']);

        new GrantSkillToAgentAction($agent, $skill)->execute();

        $this->assertTrue($agent->selectedTools()->whereKey($tool->getId())->exists());
        $this->assertDatabaseHas('nervous_system_agent_tools', [
            'agent_id' => $agent->getId(),
            'tool_id' => $tool->getId(),
            'is_active' => true,
            'is_deleted' => false,
        ], 'intelligence');
    }

    public function testUnknownDeclaredToolsAreLoggedWithoutFailingTheSkillGrant(): void
    {
        Log::spy();
        $agent = $this->createAgent();
        $tool = $this->createTool('Read People');
        $missingName = 'Missing Tool ' . uniqid();
        $skill = $this->createSkill(tools: ['Read People', $missingName]);

        $grant = new GrantSkillToAgentAction($agent, $skill)->execute();

        $this->assertTrue($grant->exists);
        $this->assertTrue($agent->selectedTools()->whereKey($tool->getId())->exists());
        Log::shouldHaveReceived('warning')->with(
            'A skill declares tools that are unavailable to its agent.',
            Mockery::on(fn (array $context): bool => in_array($missingName, $context['tool_names'], true)),
        );
    }

    public function testGrantingASkillWithoutDeclaredToolsDoesNotChangeTheAgentsTools(): void
    {
        $agent = $this->createAgent();
        $this->createTool('Read People');

        new GrantSkillToAgentAction($agent, $this->createSkill())->execute();

        $this->assertSame(0, $agent->selectedTools()->count());
    }

    public function testRevokingASkillLeavesItsToolsEnabled(): void
    {
        $agent = $this->createAgent();
        $tool = $this->createTool('Read People');
        $grant = new GrantSkillToAgentAction($agent, $this->createSkill(tools: ['Read People']))->execute();

        new RevokeSkillFromAgentAction($grant)->execute();

        $this->assertTrue($agent->selectedTools()->whereKey($tool->getId())->exists());
    }

    public function testGrantedSkillsReachTheAgentAsLoadableSkills(): void
    {
        $agent = $this->createAgent();
        $skill = $this->createSkill(
            description: 'How to answer a quote request.',
            instructions: '1. Confirm the product. 2. Check stock.',
            files: ['checklist.md' => 'Never quote out of stock.'],
        );
        new GrantSkillToAgentAction($agent, $skill)->execute();

        $skills = new AgentSkillService()->skillsFor($agent, CapabilityFrameworkEnum::NEURON);

        $this->assertCount(1, $skills);
        $this->assertSame($skill->name, $skills[0]->name);
        $this->assertSame('How to answer a quote request.', (string) $skills[0]->description);
        $this->assertSame('1. Confirm the product. 2. Check stock.', (string) $skills[0]->instructions);
        $this->assertSame(['checklist.md' => 'Never quote out of stock.'], $skills[0]->files);
        $this->assertNull($skills[0]->path);
    }

    public function testASkillWithNoInstructionsIsNotOffered(): void
    {
        $agent = $this->createAgent();
        new GrantSkillToAgentAction($agent, $this->createSkill(instructions: null))->execute();

        $this->assertSame([], new AgentSkillService()->skillsFor($agent, CapabilityFrameworkEnum::NEURON));
    }

    public function testASkillForAnotherFrameworkIsNotOffered(): void
    {
        $agent = $this->createAgent();
        new GrantSkillToAgentAction($agent, $this->createSkill(frameworks: ['neuron']))->execute();

        $this->assertSame([], new AgentSkillService()->skillsFor($agent, CapabilityFrameworkEnum::LARAVEL));
    }

    public function testACompanysOwnSkillWinsOverAnAppWideSkillOfTheSameName(): void
    {
        $agent = $this->createAgent();
        $name = $this->uniqueName();
        $mine = $this->createSkill(name: $name, instructions: 'our procedure', company: $this->company());
        $appWide = $this->createSkill(name: $name, instructions: 'app-wide procedure');
        new GrantSkillToAgentAction($agent, $mine)->execute();
        new GrantSkillToAgentAction($agent, $appWide)->execute();

        $skills = new AgentSkillService()->skillsFor($agent, CapabilityFrameworkEnum::NEURON);

        $this->assertCount(1, $skills);
        $this->assertSame('our procedure', (string) $skills[0]->instructions);
    }

    public function testLoadingASkillStampsWhenItWasLastUsed(): void
    {
        $agent = $this->createAgent();
        $skill = $this->createSkill();
        $grant = new GrantSkillToAgentAction($agent, $skill)->execute();
        $this->assertNull($grant->last_used_at);

        new AgentSkillService()->recordUse($agent, CapabilityFrameworkEnum::NEURON, $skill->name);

        $this->assertNotNull($grant->refresh()->last_used_at);
    }

    public function testOnlyTheSkillTheAgentIsServedIsStampedWhenTwoShareAName(): void
    {
        $agent = $this->createAgent();
        $name = $this->uniqueName();
        $mine = new GrantSkillToAgentAction($agent, $this->createSkill(name: $name, company: $this->company()))->execute();
        $shadowed = new GrantSkillToAgentAction($agent, $this->createSkill(name: $name))->execute();

        new AgentSkillService()->recordUse($agent, CapabilityFrameworkEnum::NEURON, $name);

        $this->assertNotNull($mine->refresh()->last_used_at);
        $this->assertNull($shadowed->refresh()->last_used_at);
    }

    private function app(): Apps
    {
        return app(Apps::class);
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function otherCompany(): Companies
    {
        return Companies::factory()->create();
    }

    private function uniqueName(): string
    {
        return 'skill-' . uniqid();
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $frameworks
     * @param list<string> $tools
     */
    private function createSkill(
        ?string $name = null,
        ?string $description = 'A test skill.',
        ?string $instructions = 'Do the thing.',
        array $files = [],
        array $frameworks = ['neuron', 'laravel'],
        ?Companies $company = null,
        array $tools = [],
    ): Skill {
        $definition = $instructions === null ? null : ['instructions' => $instructions, 'files' => $files];
        if ($definition !== null && $tools !== []) {
            $definition['tools'] = $tools;
        }

        return new CreateSkillAction(
            new SkillData(
                app: $this->app(),
                name: $name ?? $this->uniqueName(),
                frameworks: $frameworks,
                description: $description,
                definition: $definition,
                company: $company,
            ),
        )->execute();
    }

    private function createTool(string $name): Tool
    {
        return Tool::create([
            'apps_id' => $this->app()->getId(),
            'name' => $name,
            'frameworks' => ['neuron'],
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }

    private function createAgent(): Agent
    {
        $type = AgentType::factory()
            ->withAppId($this->app()->getId())
            ->create(['provider' => 'neuron']);

        return Agent::factory()
            ->withAppId($this->app()->getId())
            ->withCompanyId($this->company()->getId())
            ->create(['agent_type_id' => $type->getId()]);
    }
}
