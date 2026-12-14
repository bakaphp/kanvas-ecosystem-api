<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Intelligence\Mutations\AgentManagementMutation;
use App\GraphQL\Intelligence\Mutations\VoiceAgentToolMutation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\StateEnums;
use Kanvas\Intelligence\Agents\Actions\Voice\RunVoiceAgentToolAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Capability\Actions\CreateToolAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Tool as ToolData;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\Tool as NeuronTool;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;

class VoiceToolCallerTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence'];

    private Apps $testApp;
    private Companies $company;
    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testApp = app(Apps::class);
        $this->company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
        // The tool runs as the company's AI user; the caller is handed over on top of it.
        $this->company->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());
        $this->agent = Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['voice_config' => ['recognize_staff_by_phone' => true]]);

        $toolIds = array_map(
            fn (string $handler): int => new CreateToolAction(
                new ToolData(
                    app: $this->testApp,
                    name: 'voice-tool-' . uniqid(),
                    frameworks: ['neuron'],
                    toolType: ToolTypeEnum::CUSTOM,
                    handler: $handler,
                ),
            )->execute()->getId(),
            [WhoIsCallingVoiceTool::class, AdminOnlyVoiceTool::class, AnyoneVoiceTool::class]
        );
        $this->agent->selectedTools()->sync($toolIds);
    }

    protected function tearDown(): void
    {
        // Company settings are cached past the test's transaction.
        $this->company->del(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value);

        parent::tearDown();
    }

    public function testAStaffMemberCallingInIsWhoTheToolActsFor(): void
    {
        $staff = $this->member('+1 (809) 555-7101');

        $result = $this->runTool('+18095557101', 'inbound');

        $this->assertSame($staff->getId(), $result['human_id']);
        $this->assertSame($staff->getId(), $result['requesting_id']);
    }

    public function testWithoutTheAgentsOptInNobodyIsRecognized(): void
    {
        $this->member('8095557107');
        $this->agent->voice_config = [];
        $this->agent->saveQuietly();

        $result = $this->runTool('+18095557107', 'inbound');

        $this->assertNull($result['human_id']);
        $this->assertNull($result['requesting_id']);
    }

    public function testTheRuntimesCallInfoReachesTheTool(): void
    {
        $staff = $this->member('8095557108');

        $result = new VoiceAgentToolMutation()->run(null, [
            'agent_uuid' => $this->agent->uuid,
            'tool_name' => 'who_is_calling',
            'caller_number' => '+18095557108',
            'call_direction' => 'inbound',
        ]);

        $this->assertSame($staff->getId(), $result['human_id']);
    }

    public function testOnlyAnAdminTurnsOnRecognizingStaffByPhone(): void
    {
        $this->agent->voice_config = [];
        $this->agent->saveQuietly();
        $member = $this->member('8095557109');
        $member->set(Companies::cacheKey(), $this->company->getId());
        Bouncer::scope()->to(RolesEnums::getScope($this->testApp));
        Bouncer::retract(RolesEnums::ADMIN->value)->from($member);
        Bouncer::retract(RolesEnums::OWNER->value)->from($member);
        Bouncer::refreshFor($member);
        $this->actingAs($member);

        $updated = $this->saveVoiceConfig(['recognize_staff_by_phone' => true, 'language' => 'es']);

        $this->assertArrayNotHasKey('recognize_staff_by_phone', $updated->voice_config);
        $this->assertSame('es', $updated->voice_config['language']);
    }

    public function testAnAdminTurnsOnRecognizingStaffByPhone(): void
    {
        $updated = $this->saveVoiceConfig(['recognize_staff_by_phone' => true]);

        $this->assertTrue($updated->recognizesStaffByPhone());
    }

    public function testANumberNoUserHasIdentifiesNobody(): void
    {
        $result = $this->runTool('+18095557102', 'inbound');

        $this->assertNull($result['human_id']);
        $this->assertNull($result['requesting_id']);
    }

    public function testAnOutboundCallNeverActsAsAUser(): void
    {
        $this->member('8095557103');

        $result = $this->runTool('+18095557103', 'outbound');

        $this->assertNull($result['human_id']);
    }

    public function testTwoUsersSharingTheNumberIdentifyNobody(): void
    {
        $this->member('8095557104');
        $this->member('+18095557104');

        $result = $this->runTool('+18095557104', 'inbound');

        $this->assertNull($result['human_id']);
    }

    public function testAMemberOfAnotherCompanyIsNotTheCaller(): void
    {
        $outsider = $this->createUser();
        $outsider->cell_phone_number = '8095557105';
        $outsider->saveQuietly();

        $result = $this->runTool('+18095557105', 'inbound');

        $this->assertNull($result['human_id']);
    }

    public function testAnOlderRuntimeWithoutCallInfoIdentifiesNobody(): void
    {
        $this->member('8095557106');

        $result = new RunVoiceAgentToolAction($this->agent, 'who_is_calling', [])->execute();

        $this->assertNull($result['human_id']);
    }

    public function testAnUnknownCallerIsDeniedAnAdminToolEvenThoughTheAiUserIsAnAdmin(): void
    {
        // The tool's context user is the AI user; it must not be what the admin check reads.
        $this->assertTrue(auth()->user()->isAdmin());

        $result = $this->runTool('+18095557110', 'inbound', 'admin_only_probe');

        $this->assertFalse($result['created']);
        $this->assertSame('Only an administrator can perform this action.', $result['message']);
    }

    public function testAnOutboundCallIsDeniedAnAdminTool(): void
    {
        $this->admin($this->member('8095557111'));

        $result = $this->runTool('+18095557111', 'outbound', 'admin_only_probe');

        $this->assertFalse($result['created']);
    }

    public function testAnAdminStaffMemberCallingInMayUseAnAdminTool(): void
    {
        $staff = $this->admin($this->member('8095557112'));

        $result = $this->runTool('+18095557112', 'inbound', 'admin_only_probe');

        $this->assertSame(['allowed' => true, 'requesting_id' => $staff->getId()], $result);
    }

    public function testANonAdminStaffMemberCallingInIsDeniedAnAdminTool(): void
    {
        $staff = $this->member('8095557113');
        Bouncer::scope()->to(RolesEnums::getScope($this->testApp));
        Bouncer::retract(RolesEnums::ADMIN->value)->from($staff);
        Bouncer::retract(RolesEnums::OWNER->value)->from($staff);
        Bouncer::refreshFor($staff);

        $result = $this->runTool('+18095557113', 'inbound', 'admin_only_probe');

        $this->assertFalse($result['created']);
    }

    public function testAnUnknownCallerStillGetsAToolWithoutAnAdminGuard(): void
    {
        $result = $this->runTool('+18095557114', 'inbound', 'anyone_probe');

        $this->assertSame(['ran' => true], $result);
    }

    /**
     * @return array<string, mixed>
     */
    private function runTool(string $callerNumber, string $direction, string $toolName = 'who_is_calling'): array
    {
        return new RunVoiceAgentToolAction(
            agent: $this->agent,
            toolName: $toolName,
            arguments: [],
            callerNumber: $callerNumber,
            callDirection: $direction,
        )->execute();
    }

    /**
     * @param array<string, mixed> $voiceConfig
     */
    private function saveVoiceConfig(array $voiceConfig): Agent
    {
        return new AgentManagementMutation()->update(null, [
            'id' => $this->agent->getId(),
            'input' => [
                'agent_type_id' => $this->agent->agent_type_id,
                'name' => $this->agent->name,
                'is_active' => true,
                'role' => [],
                'config' => [],
                'voice_config' => $voiceConfig,
            ],
        ]);
    }

    private function admin(Users $user): Users
    {
        Bouncer::scope()->to(RolesEnums::getScope($this->testApp));
        Bouncer::assign(RolesEnums::ADMIN->value)->to($user);
        Bouncer::refreshFor($user);

        return $user;
    }

    private function member(string $phone): Users
    {
        $user = $this->createUser();
        $user->cell_phone_number = $phone;
        $user->saveQuietly();
        $this->company->associateUser($user, StateEnums::YES->getValue(), $this->company->defaultBranch);
        $this->company->associateUserApp($user, $this->testApp, StateEnums::YES->getValue());

        return $user;
    }
}

/**
 * Reports who the runner handed it as the conversation human and as the requesting user.
 */
final class WhoIsCallingVoiceTool extends NeuronTool
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use RequiresHumanCaller;

    public function __construct()
    {
        $this->name = 'who_is_calling';
        $this->description = 'Test tool that reports the identified caller.';
    }

    /**
     * @return array{human_id: ?int, requesting_id: ?int}
     */
    public function __invoke(): array
    {
        return [
            'human_id' => $this->conversationHuman?->getId(),
            'requesting_id' => $this->requestingUser?->getId(),
        ];
    }
}

/**
 * An admin-only tool: reports that it ran, and for whom, only when the admin guard lets it.
 */
final class AdminOnlyVoiceTool extends NeuronTool
{
    use GuardsAdminForTool;
    use HasKanvasContext;

    public function __construct()
    {
        $this->name = 'admin_only_probe';
        $this->description = 'Test tool guarded to administrators.';
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return $this->requireAdminOrError() ?? [
            'allowed' => true,
            'requesting_id' => $this->requestingUser?->getId(),
        ];
    }
}

/**
 * A tool with no admin guard: anyone the agent talks to may use it.
 */
final class AnyoneVoiceTool extends NeuronTool
{
    use HasKanvasContext;

    public function __construct()
    {
        $this->name = 'anyone_probe';
        $this->description = 'Test tool without an admin guard.';
    }

    /**
     * @return array{ran: true}
     */
    public function __invoke(): array
    {
        return ['ran' => true];
    }
}
