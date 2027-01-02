<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Onboarding\Actions\ProvisionOnboardingItemAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\NervousSystem\Capability\Actions\CreateSkillAction;
use Kanvas\NervousSystem\Capability\Actions\GrantSkillsByNameAction;
use Kanvas\NervousSystem\Capability\Actions\InstallReleasedSkillAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Enums\SkillInstallOutcomeEnum;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Tests\TestCase;

final class ReleasedSkillsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence'];

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir() . '/released-skills-' . uniqid();
        File::ensureDirectoryExists($this->folder);
        config(['nervous-system.skills.released_path' => $this->folder]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    public function testAReleasedSkillIsInstalledAppWideWithItsFiles(): void
    {
        $name = $this->release(files: ['checklist.md' => 'Never quote out of stock.', 'examples/reply.md' => 'Hi!']);

        $action = new InstallReleasedSkillAction($this->app(), $name);
        $skill = $action->execute();

        $this->assertSame(SkillInstallOutcomeEnum::CREATED, $action->outcome());
        $this->assertSame(0, $skill->companies_id);
        $this->assertSame('How to answer a quote request.', $skill->description);
        $this->assertSame('Confirm the product, then check stock.', $skill->instructions());
        $this->assertSame(['checklist.md' => 'Never quote out of stock.', 'examples/reply.md' => 'Hi!'], $skill->bundledFiles());
        $this->assertSame(['neuron', 'laravel'], $skill->frameworks);
    }

    public function testReleasedSkillToolNamesAreInstalledFromFrontMatter(): void
    {
        $name = $this->release(tools: ['Read People', 'Update People']);

        $skill = new InstallReleasedSkillAction($this->app(), $name)->execute();

        $this->assertSame(['Read People', 'Update People'], $skill->declaredTools());
    }

    public function testInstallingAnUnchangedSkillAgainChangesNothing(): void
    {
        $name = $this->release();
        $first = new InstallReleasedSkillAction($this->app(), $name)->execute();

        $action = new InstallReleasedSkillAction($this->app(), $name);
        $second = $action->execute();

        $this->assertSame(SkillInstallOutcomeEnum::UNCHANGED, $action->outcome());
        $this->assertSame($first->id, $second->id);
        $this->assertSame('1.0.0', $second->version);
    }

    public function testFilesStoredInAnotherKeyOrderStillCountAsUnchanged(): void
    {
        $name = $this->release(files: ['long.md' => 'Long.', 'z.md' => 'Short.']);
        new InstallReleasedSkillAction($this->app(), $name)->execute();

        $action = new InstallReleasedSkillAction($this->app(), $name);
        $skill = $action->execute();

        $this->assertSame(SkillInstallOutcomeEnum::UNCHANGED, $action->outcome());
        $this->assertSame('1.0.0', $skill->version);
    }

    public function testAChangedReleaseUpdatesTheSkillAndBumpsItsVersion(): void
    {
        $name = $this->release();
        $first = new InstallReleasedSkillAction($this->app(), $name)->execute();
        $this->release(name: $name, instructions: 'A better procedure.');

        $action = new InstallReleasedSkillAction($this->app(), $name);
        $second = $action->execute();

        $this->assertSame(SkillInstallOutcomeEnum::UPDATED, $action->outcome());
        $this->assertSame($first->id, $second->id);
        $this->assertSame('A better procedure.', $second->instructions());
        $this->assertSame('1.0.1', $second->version);
    }

    public function testAReleaseIsHeldToTheSameLimitsAsAnAdmin(): void
    {
        $name = $this->release(files: ['big.md' => str_repeat('a', Skill::MAX_FILE_LENGTH + 1)]);

        $this->expectException(ValidationException::class);

        new InstallReleasedSkillAction($this->app(), $name)->execute();
    }

    public function testAFolderThatIsNotASkillIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        new InstallReleasedSkillAction($this->app(), 'not-released-' . uniqid())->execute();
    }

    public function testInstallingDoesNotGrantTheSkillToAnyone(): void
    {
        $agent = $this->createAgent();
        $skill = new InstallReleasedSkillAction($this->app(), $this->release())->execute();

        $this->assertSame(0, AgentSkill::query()->where('skill_id', $skill->id)->count());
        $this->assertSame(0, AgentSkill::query()->where('agent_id', $agent->getId())->count());
    }

    public function testTheSyncCommandInstallsEveryReleasedSkillIntoTheApp(): void
    {
        $names = [$this->release(), $this->release()];

        $this->artisan('kanvas:nervous-system:sync-skills', ['--app' => $this->app()->getId()])
            ->assertSuccessful();

        $installed = Skill::query()
            ->where('apps_id', $this->app()->getId())
            ->where('companies_id', 0)
            ->whereIn('name', $names)
            ->notDeleted()
            ->count();
        $this->assertSame(2, $installed);
    }

    public function testGrantingByNameInstallsAMissingReleasedSkillAndGrantsIt(): void
    {
        $agent = $this->createAgent();
        $name = $this->release();

        $notes = new GrantSkillsByNameAction($agent, [$name])->execute();

        $this->assertSame([], $notes);
        $this->assertSame([$name], $this->grantedNames($agent));
    }

    public function testGrantingByNamePrefersTheCompanysOwnSkill(): void
    {
        $agent = $this->createAgent();
        $name = $this->release();
        $mine = new CreateSkillAction(new SkillData(
            app: $this->app(),
            name: $name,
            frameworks: ['neuron', 'laravel'],
            description: 'Ours.',
            definition: ['instructions' => 'Our procedure.'],
            company: $this->company(),
        ))->execute();

        new GrantSkillsByNameAction($agent, [$name])->execute();

        $this->assertSame(
            [$mine->id],
            AgentSkill::query()->where('agent_id', $agent->getId())->pluck('skill_id')->all()
        );
    }

    public function testGrantingByNameTwiceGrantsOnce(): void
    {
        $agent = $this->createAgent();
        $name = $this->release();

        new GrantSkillsByNameAction($agent, [$name])->execute();
        new GrantSkillsByNameAction($agent, [$name])->execute();

        $this->assertSame(1, AgentSkill::query()->where('agent_id', $agent->getId())->count());
    }

    public function testAnUnknownSkillNameIsNotedNotThrown(): void
    {
        $agent = $this->createAgent();

        $notes = new GrantSkillsByNameAction($agent, ['no-such-skill-' . uniqid()])->execute();

        $this->assertCount(1, $notes);
        $this->assertStringContainsString('no-such-skill', $notes[0]);
    }

    public function testCompanySetupGrantsTheSkillsItsCatalogItemLists(): void
    {
        $agent = $this->createAgent();
        $name = $this->release();

        $result = new ProvisionOnboardingItemAction(
            $this->app(),
            $this->company(),
            auth()->user(),
            ['slug' => 'sally', 'kind' => 'agent', 'source_agent' => $agent->name, 'skills' => [$name]],
        )->execute();

        $this->assertSame('ready', $result['status']);
        $this->assertNull($result['error']);
        $this->assertSame([$name], $this->grantedNames($agent));
    }

    public function testCompanySetupStaysReadyWhenASkillCannotBeGranted(): void
    {
        $agent = $this->createAgent();

        $result = new ProvisionOnboardingItemAction(
            $this->app(),
            $this->company(),
            auth()->user(),
            ['slug' => 'sally', 'kind' => 'agent', 'source_agent' => $agent->name, 'skills' => ['no-such-skill-' . uniqid()]],
        )->execute();

        $this->assertSame('ready', $result['status']);
        $this->assertStringContainsString('no-such-skill', (string) $result['error']);
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $tools
     */
    private function release(
        ?string $name = null,
        string $instructions = 'Confirm the product, then check stock.',
        array $files = [],
        array $tools = [],
    ): string {
        $name ??= 'released-' . uniqid();
        $directory = $this->folder . '/' . $name;
        File::ensureDirectoryExists($directory);
        $frontMatter = "---\nname: {$name}\ndescription: How to answer a quote request.\n";
        if ($tools !== []) {
            $frontMatter .= 'tools: [' . implode(', ', array_map(static fn (string $tool): string => '"' . $tool . '"', $tools)) . "]\n";
        }
        File::put($directory . '/SKILL.md', $frontMatter . "---\n{$instructions}\n");
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname($directory . '/' . $path));
            File::put($directory . '/' . $path, $content);
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    private function grantedNames(Agent $agent): array
    {
        return AgentSkill::query()
            ->with('skill')
            ->where('agent_id', $agent->getId())
            ->active()
            ->get()
            ->map(fn (AgentSkill $grant): string => $grant->skill->name)
            ->all();
    }

    private function app(): Apps
    {
        return app(Apps::class);
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function createAgent(): Agent
    {
        $type = AgentType::factory()->withAppId($this->app()->getId())->create(['provider' => 'neuron']);

        return Agent::factory()
            ->withAppId($this->app()->getId())
            ->withCompanyId($this->company()->getId())
            ->create(['agent_type_id' => $type->getId(), 'name' => 'Skilled ' . uniqid()]);
    }
}
