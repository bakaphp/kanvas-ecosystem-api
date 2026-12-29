<?php

declare(strict_types=1);

namespace Tests\Intelligence\AgentRuntime\Runner;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ListMachinesTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\OpenOnMachineTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\TakeMachineScreenshotTool;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Tools\ToolOutput;
use Override;
use Tests\TestCase;

final class MachineDesktopToolsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    public function testAnAgentReachesTheCompanyMachinesAndOnlyTheAskersOwnComputer(): void
    {
        $agent = $this->agent();
        $me = $this->user();
        $shared = $this->machine('office-mac');
        $mine = $this->machine('my-laptop', MachineScopeEnum::PERSONAL, $me->getId());
        $this->machine('someone-elses-laptop', MachineScopeEnum::PERSONAL, $me->getId() + 999_999);
        $this->machine('ssh-box', networkMode: MachineNetworkModeEnum::SSH_EXEC);

        $this->assertSame(
            [$shared->getId(), $mine->getId()],
            MachineDesktopService::machinesFor($agent, $me)->modelKeys()
        );
        $this->assertSame([$shared->getId()], MachineDesktopService::machinesFor($agent, null)->modelKeys());
    }

    public function testListMachinesSaysWhatEachComputerHas(): void
    {
        $this->machine('office-mac');

        $result = new ListMachinesTool($this->agent(), $this->user())();

        $this->assertTrue($result['success']);
        $this->assertSame('office-mac', $result['machines'][0]['name']);
        $this->assertTrue($result['machines'][0]['online']);
        $this->assertSame('darwin', $result['machines'][0]['os']);
        $this->assertSame(['Google Chrome'], $result['machines'][0]['browsers']);
    }

    public function testOpenRunsMacOsOpenWithTheAppAndTheFile(): void
    {
        $machine = $this->machine('office-mac');
        $commands = $this->fakeCommands($machine, "__exit:0\n");

        $result = new OpenOnMachineTool($this->agent(), $this->user(), $commands)(
            $machine->getId(),
            'Microsoft Word',
            '~/Documents/Q4 plan.docx'
        );

        $this->assertTrue($result['success']);
        $this->assertStringStartsWith(
            "open -a 'Microsoft Word' \"\$HOME\"/'Documents/Q4 plan.docx'",
            $commands->scripts[0]
        );
    }

    public function testOpenSaysWhichAppIsReallyInFront(): void
    {
        $machine = $this->machine('office-mac');
        $open = fn (string $front, string $app): array => new OpenOnMachineTool(
            $this->agent(),
            $this->user(),
            $this->fakeCommands($machine, "\"LSDisplayName\"=\"{$front}\"\n__exit:0\n")
        )($machine->getId(), $app);

        $behind = $open('Code', 'TextEdit');

        $this->assertTrue($behind['success']);
        $this->assertSame('Code', $behind['front_app']);
        $this->assertStringContainsString('Code is in front, not TextEdit', (string) json_encode($behind));
        $this->assertStringContainsString('Code is in front, not Xcode', (string) json_encode($open('Code', 'Xcode')));
        $this->assertStringNotContainsString('is in front', (string) json_encode($open('TextEdit', 'TextEdit')));
        $this->assertStringNotContainsString('is in front', (string) json_encode($open('Code', 'Visual Studio Code')));
    }

    public function testAnotherMonitorCanBeShownToThePerson(): void
    {
        $machine = $this->machine('office-mac');
        $commands = $this->fakeCommands($machine, base64_encode($this->jpeg()));

        new TakeMachineScreenshotTool($this->agent(), $this->user(), $commands)($machine->getId(), 2);

        $this->assertStringContainsString('-D 2 ', $commands->scripts[0]);
    }

    public function testAnAppMacOsCannotFindReadsAsAFailure(): void
    {
        $machine = $this->machine('office-mac');
        $commands = $this->fakeCommands($machine, "Unable to find application named 'Wurd'\n__exit:1\n");

        $result = new OpenOnMachineTool($this->agent(), $this->user(), $commands)($machine->getId(), 'Wurd');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString("Unable to find application named 'Wurd'", $result['error']);
    }

    public function testOpenRefusesWhatCouldBeReadAsAFlagAndAMachineThatIsNotAMac(): void
    {
        $mac = $this->machine('office-mac');
        $linux = $this->machine('linux-box', os: 'linux');
        $commands = $this->fakeCommands($mac, "__exit:0\n");
        $tool = new OpenOnMachineTool($this->agent(), $this->user(), $commands);

        $this->assertFalse($tool($mac->getId(), target: '-a Terminal')['success']);
        $this->assertFalse($tool($linux->getId(), target: 'https://kanvas.dev')['success']);
        $this->assertSame([], $commands->scripts);
    }

    public function testSomeoneElsesComputerIsNotFound(): void
    {
        $theirs = $this->machine('their-laptop', MachineScopeEnum::PERSONAL, $this->user()->getId() + 999_999);

        $result = new OpenOnMachineTool($this->agent(), $this->user(), $this->fakeCommands($theirs, "__exit:0\n"))(
            $theirs->getId(),
            'Safari'
        );

        $this->assertSame('not_found', $result['outcome']);
    }

    public function testTheScreenshotReachesTheModelAsAnImage(): void
    {
        $machine = $this->machine('office-mac');
        $jpeg = $this->jpeg();
        $commands = $this->fakeCommands($machine, base64_encode($jpeg) . "\n");

        $result = new TakeMachineScreenshotTool($this->agent(), $this->user(), $commands)($machine->getId());

        $this->assertInstanceOf(ToolOutput::class, $result);
        $images = array_values(array_filter($result->getBlocks(), fn ($block) => $block instanceof ImageContent));
        $this->assertCount(1, $images);
        $this->assertSame(base64_encode($jpeg), $images[0]->content);
        $this->assertStringContainsString('screencapture -x -t jpg', $commands->scripts[0]);

        $text = json_decode($result->getText(), true);
        $this->assertTrue($text['success']);
        $this->assertNotEmpty($text['file_url'], 'the person gets a link to the screenshot');
    }

    public function testAMonitorThatDoesNotExistIsNotReportedAsAMissingPermission(): void
    {
        $machine = $this->machine('office-mac');
        $commands = $this->fakeCommands($machine, "screencapture: Invalid display specified. Only 1 display.\n");

        $result = new TakeMachineScreenshotTool($this->agent(), $this->user(), $commands)($machine->getId(), 4);

        $this->assertStringContainsString('has no display 4', $result['error']);
        $this->assertStringNotContainsString('Screen Recording', $result['error']);
    }

    public function testAScreenshotWithoutScreenRecordingPermissionSaysWhatToAllow(): void
    {
        $machine = $this->machine('office-mac');
        $commands = $this->fakeCommands($machine, "could not create image from display\n");

        $result = new TakeMachineScreenshotTool($this->agent(), $this->user(), $commands)($machine->getId());

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Screen Recording', $result['error']);
    }

    public function testWithoutAnInjectedChannelTheToolGoesThroughTheMachinesAgent(): void
    {
        $machine = $this->machine('office-mac');
        $machine->is_connected = false;
        $machine->saveOrFail();

        $result = new OpenOnMachineTool($this->agent(), $this->user())($machine->getId(), 'Safari');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('offline', $result['error']);
    }

    private function jpeg(): string
    {
        $canvas = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($canvas);

        return (string) ob_get_clean();
    }

    private function agent(): Agent
    {
        $app = app(Apps::class);
        $company = $this->user()->getCurrentCompany();
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => SelfHostedProgrammingAgent::class,
        ]);

        return Agent::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create([
            'agent_type_id' => $type->getId(),
            'user_id' => $this->user()->getId(),
        ]);
    }

    private function machine(
        string $name,
        MachineScopeEnum $scope = MachineScopeEnum::COMPANY,
        ?int $usersId = null,
        MachineNetworkModeEnum $networkMode = MachineNetworkModeEnum::RUNNER,
        string $os = 'darwin',
    ): AgentMachine {
        $machine = new AgentMachine();
        $machine->apps_id = app(Apps::class)->getId();
        $machine->companies_id = $this->user()->getCurrentCompany()->getId();
        $machine->users_id = $usersId;
        $machine->scope = $scope->value;
        $machine->name = $name;
        $machine->slug = $name . '-' . uniqid();
        $machine->host = $name . '.local';
        $machine->ssh_user = '';
        $machine->ssh_private_key = '';
        $machine->network_mode = $networkMode->value;
        $machine->runtime = 'host';
        $machine->runner_capabilities = [
            'machine' => ['os' => $os, 'os_version' => '15.8'],
            'browsers' => [['name' => 'Google Chrome', 'path' => '/Applications/Google Chrome.app']],
        ];
        $machine->is_active = true;
        $machine->is_connected = true;
        $machine->last_ping_at = now()->toDateTimeString();
        $machine->saveOrFail();

        return $machine;
    }

    private function fakeCommands(AgentMachine $machine, string $output): RunnerCommandService
    {
        return new class ($machine, $output) extends RunnerCommandService {
            /** @var list<string> */
            public array $scripts = [];

            public function __construct(AgentMachine $machine, private readonly string $output)
            {
                parent::__construct($machine);
            }

            #[Override]
            public function shell(string $script, int $timeoutSeconds): string
            {
                $this->scripts[] = $script;

                return $this->output;
            }
        };
    }

    private function user(): Users
    {
        return auth()->user();
    }
}
