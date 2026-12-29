<?php

declare(strict_types=1);

namespace Tests\Intelligence\AgentRuntime\Runner;

use App\Http\Middleware\AuthenticateRunnerMachine;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Exceptions\ScreenNotSeenException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerClickTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerKeysTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerScreenshotTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\ComputerTypeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\MachineComputerTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\OpenOnMachineTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\TakeMachineScreenshotTool;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Tools\ToolOutput;
use Override;
use Tests\TestCase;

/**
 * Seeing and using a Mac's screen through NOCA, which the machine's kanvas-agent runs: the model sees a
 * scaled-down screenshot, and its coordinates reach NOCA in the capture's own pixels.
 */
final class MachineComputerTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    public function testTheModelSeesAScaledScreenAndItsClicksLandInCapturePixels(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine);
        $computer = new MachineComputerService($machine, $noca);

        $shot = $computer->screenshot();
        $computer->click(100, 50);

        $this->assertSame(MachineComputerService::MODEL_IMAGE_MAX_WIDTH, $shot['width']);
        $this->assertSame(800, $shot['height']);
        $click = $noca->requestsTo('/mouse/click')[0];
        $this->assertSame('state-1', $click['body']['state_id']);
        $this->assertSame(['space' => 'capture_px', 'x' => 200, 'y' => 100], $click['body']['target']['point']);
        $this->assertCount(1, $noca->requestsTo('/screenshot/'), 'the click used the state the model saw');
    }

    public function testEveryDisplayCanBeSeenAndTheLastOneIsKept(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine, displays: [
            ['display_id' => '7', 'primary' => false],
            ['display_id' => '9', 'primary' => true],
        ]);
        $computer = new MachineComputerService($machine, $noca, viewer: 'one');

        $this->assertSame(['display' => 1, 'displays' => 2], array_intersect_key(
            $computer->screenshot(),
            ['display' => true, 'displays' => true]
        ));
        $computer->screenshot(2);
        $computer->click(100, 50);
        $computer->keys('cmd+n');
        new MachineComputerService($machine, $noca, viewer: 'another')->screenshot();

        $this->assertSame(
            ['9', '7', '7', '9'],
            array_column(array_column($noca->requestsTo('/screenshot/'), 'query'), 'display_id'),
            'main, second, second again for the shortcut, and main for another conversation'
        );
        $this->assertSame('state-2', $noca->requestsTo('/mouse/click')[0]['body']['state_id']);

        $nowMain = $this->noca($machine, displays: [
            ['display_id' => '7', 'primary' => true],
            ['display_id' => '9', 'primary' => false],
        ]);
        new MachineComputerService($machine, $nowMain, viewer: 'one')->screenshot();
        $unplugged = $this->noca($machine, displays: [['display_id' => '9', 'primary' => true]]);
        new MachineComputerService($machine, $unplugged, viewer: 'one')->screenshot();

        $this->assertSame('7', $nowMain->requestsTo('/screenshot/')[0]['query']['display_id']);
        $this->assertSame('9', $unplugged->requestsTo('/screenshot/')[0]['query']['display_id']);

        $this->expectExceptionMessage('has no display 3; it has 2.');
        $computer->screenshot(3);
    }

    /**
     * NOCA reports why beside the result's execution, as error: {code, message}.
     */
    public function testARefusalSaysWhyWhenNocaDoes(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine, actionStatus: 'refused', actionReason: 'The captured root does not own current focus.');

        $result = new ComputerTypeTool($this->agent(), $this->user(), $noca)($machine->getId(), 'Hello');

        $this->assertStringContainsString(
            '(refused): visual_focus_precondition_failed: The captured root does not own current focus.',
            $result['error']
        );
        $this->assertStringContainsString('visual_focus_precondition_failed', (string) $this->recorded($machine)[0]['error']);
    }

    public function testTextNocaCannotProveFocusForIsTypedThroughTheMacsKeyboard(): void
    {
        $machine = $this->machine();
        $noca = $this->noca(
            $machine,
            actionStatus: 'refused',
            actionReason: 'The captured root does not own current focus.',
            shellOutput: "KANVAS_TYPED:Google Chrome\n",
        );

        $result = new ComputerTypeTool($this->agent(), $this->user(), $noca)($machine->getId(), '-hola beno');

        $this->assertTrue($result['success']);
        $this->assertSame('Google Chrome', $result['typed_into']);
        $this->assertStringContainsString('Google Chrome', (string) $result['note']);
        $this->assertStringContainsString('keystroke', $noca->shells[0]);
        $this->assertStringEndsWith("'x-hola beno'", $noca->shells[0], 'Prefixed, so a leading dash is never an option.');
    }

    public function testAMacThatRefusesKeystrokesSaysWhatToGrant(): void
    {
        $machine = $this->machine();
        $noca = $this->noca(
            $machine,
            actionStatus: 'refused',
            actionReason: 'The captured root does not own current focus.',
            shellOutput: 'execution error: osascript is not allowed to send keystrokes. (1002)',
        );

        $result = new ComputerTypeTool($this->agent(), $this->user(), $noca)($machine->getId(), 'Hello');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not allowed to send keystrokes', $result['error']);
        $this->assertStringContainsString('Accessibility', $result['error']);
    }

    public function testAStateTooOldToActOnIsObservedAgainFirst(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine);
        $stale = ['state_id' => 'stale', 'scale' => 2.0, 'taken_at' => time() - 25];
        Cache::put('machine-computer-state:' . $machine->getId() . ':', $stale, 60);

        new MachineComputerService($machine, $noca)->type('Hello');

        $this->assertCount(1, $noca->requestsTo('/screenshot/'));
        $this->assertSame('state-1', $noca->requestsTo('/keyboard/type')[0]['body']['state_id']);
        $this->assertSame(['focused' => true], $noca->requestsTo('/keyboard/type')[0]['body']['target']);
    }

    public function testAKeyIsAPressAndSeveralArePressedTogether(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine);
        $computer = new MachineComputerService($machine, $noca);

        $computer->keys('enter');
        $computer->keys('Cmd + S');

        $this->assertSame('enter', $noca->requestsTo('/keyboard/keyPress')[0]['body']['key']);
        $this->assertSame(['cmd', 's'], $noca->requestsTo('/keyboard/hotkey')[0]['body']['keys']);
    }

    public function testAnActionNocaDidNotDispatchReadsAsAFailure(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine, actionStatus: 'refused');

        $agent = $this->agent();
        new ComputerScreenshotTool($agent, $this->user(), $noca)($machine->getId());
        $result = new ComputerClickTool($agent, $this->user(), $noca)($machine->getId(), 10, 10);
        $recorded = $this->recorded($machine);
        $this->assertFalse($recorded[0]['succeeded']);
        $this->assertStringContainsString('did not go through', (string) $recorded[0]['error'], 'The record says why.');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('refused', $result['error']);
    }

    /**
     * `cleanup.status` shares words with `execution.status`; a click that happened is not a failure
     * because its cleanup could not be confirmed.
     */
    public function testAFailedCleanupDoesNotUndoADispatchedAction(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine, cleanupStatus: 'failed');

        $result = new ComputerTypeTool($this->agent(), $this->user(), $noca)($machine->getId(), 'Hello');

        $this->assertTrue($result['success']);
    }

    public function testARiskyClickWaitsForThePersonToConfirmOnALaterTurn(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine);
        $click = new ComputerClickTool($this->agent(), $this->user(), $noca);
        $look = new ComputerScreenshotTool($this->agent(), $this->user(), $noca);

        $look->withTurn('thread-1', 'turn-1')($machine->getId());
        $asked = $click->withTurn('thread-1', 'turn-1')($machine->getId(), 10, 10, consequence: 'sends');

        $this->assertIsArray($asked);
        $this->assertFalse($asked['executed']);
        $this->assertSame('confirmation_required', $asked['status']);
        $this->assertStringContainsString('click at 10, 10, which sends something', $asked['summary']);
        $this->assertSame([], $this->recorded($machine), 'Nothing happened, so nothing is recorded.');

        $sameTurn = $click->withTurn('thread-1', 'turn-1')($machine->getId(), 10, 10, consequence: 'sends');
        $this->assertFalse($sameTurn['executed'], 'Not in the turn that asked.');

        // The next turn: the agent does not have the token (history keeps its words, not tool results), and it
        // looked again before acting, so the same button is a few pixels away.
        $look->withTurn('thread-1', 'turn-2')($machine->getId());
        $done = $click->withTurn('thread-1', 'turn-2', 'yes, send it')($machine->getId(), 12, 9, consequence: 'sends');

        $this->assertTrue($done['success']);
        $recorded = $this->recorded($machine);
        $this->assertCount(1, $recorded);
        $this->assertSame('sends', $recorded[0]['consequence']);
        $this->assertSame($this->user()->getId(), $recorded[0]['confirmed_by_users_id']);
    }

    public function testANoCancelsAndAnUnclearAnswerIsNotAYes(): void
    {
        $machine = $this->machine();
        $type = new ComputerTypeTool($this->agent(), $this->user(), $this->noca($machine));
        $send = fn (string $turn, ?string $said): array => $type
            ->withTurn('thread-1', $turn, $said)($machine->getId(), 'Hello team', consequence: 'sends');

        $send('turn-1', 'tell the team hello');
        $unclear = $send('turn-2', 'who is on that list?');
        $this->assertSame('denied', $unclear['outcome']);
        $this->assertSame([], $this->recorded($machine));

        $this->assertTrue($send('turn-3', 'ok go')['success'], 'Still waiting, so a clear yes does it.');
        $this->assertCount(1, $this->recorded($machine));

        $send('turn-4', 'tell them again');
        $this->assertSame('denied', $send('turn-5', 'No, do not send')['outcome']);
        $this->assertSame('confirmation_required', $send('turn-6', 'yes')['status'], 'Cancelled: shown again first.');
        $this->assertCount(1, $this->recorded($machine));
    }

    public function testAnOldLookIsNeverClickedOn(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine);
        $computer = new MachineComputerService($machine, $noca);
        $computer->screenshot();

        $this->travel(26)->seconds();
        $result = new ComputerClickTool($this->agent(), $this->user(), $noca)($machine->getId(), 10, 10);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('computer_screenshot', $result['note']);
        $this->assertSame([], $noca->requestsTo('/mouse/click'));
        $this->assertSame([], $this->recorded($machine));
    }

    public function testOneConversationUsesTheScreenAtATime(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine);
        $first = new MachineComputerService($machine, $noca, viewer: 'first');
        $second = new MachineComputerService($machine, $noca, viewer: 'second');

        $first->screenshot();
        $second->screenshot();
        $first->click(10, 10);

        try {
            $second->click(10, 10);
            $this->fail('The first conversation still has the screen.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Another conversation is using', $e->getMessage());
        }

        $this->travel(91)->seconds();

        try {
            $second->type('Hello');
            $this->fail('It has not looked since the first one acted.');
        } catch (ScreenNotSeenException) {
            $this->assertSame([], $noca->requestsTo('/keyboard/type'));
        }

        $second->screenshot();
        $second->type('Hello');
        $this->assertCount(1, $noca->requestsTo('/keyboard/type'));
    }

    /** A confirmation for one text must not send another. */
    public function testAConfirmationCoversOnlyTheTextThePersonSaw(): void
    {
        $machine = $this->machine();
        $type = new ComputerTypeTool($this->agent(), $this->user(), $this->noca($machine));

        $type->withTurn('thread-1', 'turn-1')($machine->getId(), 'Hello team', consequence: 'sends');
        $other = $type->withTurn('thread-1', 'turn-2')($machine->getId(), 'Something else', consequence: 'sends');

        $this->assertFalse($other['executed']);
        $this->assertSame('confirmation_required', $other['status']);
        $this->assertSame([], $this->recorded($machine));
    }

    public function testARiskyActionWithNobodyThereIsRefused(): void
    {
        $machine = $this->machine();

        $result = new ComputerKeysTool($this->agent(), null, $this->noca($machine))
            ->withTurn('thread-1', 'turn-1')($machine->getId(), 'enter', consequence: 'pays');

        $this->assertFalse($result['executed']);
        $this->assertSame('denied', $result['outcome']);
        $this->assertSame([], $this->recorded($machine));
    }

    public function testEveryActionIsRecordedOnTheMachine(): void
    {
        $machine = $this->machine();

        new ComputerTypeTool($this->agent(), $this->user(), $this->noca($machine))($machine->getId(), str_repeat('a', 300));

        $recorded = $this->recorded($machine);
        $this->assertCount(1, $recorded);
        $this->assertSame('computer_type', $recorded[0]['tool']);
        $this->assertSame('none', $recorded[0]['consequence']);
        $this->assertTrue($recorded[0]['succeeded']);
        $this->assertSame(200, mb_strlen($recorded[0]['details']['text']), 'Typed text is kept short.');
    }

    /** One short TextEdit file takes 11 screenshots, past Neuron's default of 10 per turn. */
    public function testComputerToolsAllowTheRepeatsComputerUseNeeds(): void
    {
        $this->assertSame(60, new ComputerScreenshotTool($this->agent(), $this->user())->getMaxRuns());
        $this->assertSame(60, new ComputerKeysTool($this->agent(), $this->user())->getMaxRuns());
        $this->assertSame(30, new TakeMachineScreenshotTool($this->agent(), $this->user())->getMaxRuns());
        $this->assertSame(30, new OpenOnMachineTool($this->agent(), $this->user())->getMaxRuns());
    }

    public function testAMissingMacPermissionIsNamed(): void
    {
        $machine = $this->machine();
        $noca = $this->noca($machine, screenshotError: 'unsupported_capability');

        $result = new ComputerScreenshotTool($this->agent(), $this->user(), $noca)($machine->getId());

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Accessibility', $result['error']);
    }

    public function testTheScreenshotToolHandsTheModelTheImage(): void
    {
        $machine = $this->machine();

        $result = new ComputerScreenshotTool($this->agent(), $this->user(), $this->noca($machine))($machine->getId());

        $this->assertInstanceOf(ToolOutput::class, $result);
        $images = array_filter($result->getBlocks(), fn ($block) => $block instanceof ImageContent);
        $this->assertCount(1, $images);
        $this->assertStringContainsString('"width":1280', $result->getText());
    }

    public function testNocaIsInstalledOnlyOnAMacItWasTurnedOnFor(): void
    {
        $mac = $this->machine();
        $linux = $this->machine(os: 'linux');

        $this->assertSame([], MachineComputerService::artifactsFor($mac));

        $mac->set(MachineComputerService::ENABLED_KEY, 1);
        $linux->set(MachineComputerService::ENABLED_KEY, 1);

        $artifacts = MachineComputerService::artifactsFor($mac);
        $this->assertSame('noca', $artifacts[0]->name);
        $this->assertSame(MachineComputerService::NOCA_ARCHIVE_SHA256, $artifacts[0]->sha256);
        $this->assertSame([], MachineComputerService::artifactsFor($linux));
    }

    public function testTheHelloOfAMacWithTheDesktopWorkerListsNoca(): void
    {
        $token = (string) $this->postJson('/v1/runner/enroll', [
            'name' => 'mac-' . uniqid(),
            'hostname' => 'mac.local',
            'os' => 'darwin',
            'arch' => 'arm64',
        ])->assertCreated()->json('token');
        $headers = [AuthenticateRunnerMachine::HEADER => $token];
        $hello = ['capabilities' => ['machine' => ['os' => 'darwin']]];

        $this->postJson('/v1/runner/hello', $hello, $headers)->assertOk();
        AgentMachine::findRunnerByToken($token)->set(MachineComputerService::ENABLED_KEY, 1);

        $provision = $this->postJson('/v1/runner/hello', $hello, $headers)->assertOk()->json('provision');
        $names = array_column($provision, 'name');

        $this->assertContains('noca', $names);
    }

    private function agent(): Agent
    {
        $app = app(Apps::class);
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => SelfHostedProgrammingAgent::class,
        ]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($this->user()->getCurrentCompany()->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'user_id' => $this->user()->getId(),
            ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recorded(AgentMachine $machine): array
    {
        return LedgerEvent::query()
            ->where('event_type', MachineComputerTool::LEDGER_EVENT)
            ->where('source_entity_type', AgentMachine::class)
            ->where('source_entity_id', $machine->getId())
            ->orderBy('id')
            ->get()
            ->map(fn (LedgerEvent $event): array => (array) $event->payload)
            ->all();
    }

    private function machine(string $os = 'darwin'): AgentMachine
    {
        $machine = new AgentMachine();
        $machine->apps_id = app(Apps::class)->getId();
        $machine->companies_id = $this->user()->getCurrentCompany()->getId();
        $machine->scope = 'company';
        $machine->name = 'mac-' . uniqid();
        $machine->slug = $machine->name;
        $machine->host = 'mac.local';
        $machine->ssh_user = '';
        $machine->ssh_private_key = '';
        $machine->network_mode = MachineNetworkModeEnum::RUNNER->value;
        $machine->runtime = 'host';
        $machine->runner_capabilities = ['machine' => ['os' => $os]];
        $machine->is_active = true;
        $machine->is_connected = true;
        $machine->last_ping_at = now()->toDateTimeString();
        $machine->saveOrFail();

        return $machine;
    }

    /**
     * NOCA as the machine's agent relays it: a 2560×1600 screen and actions that report their execution.
     */
    private function noca(
        AgentMachine $machine,
        string $actionStatus = 'dispatched',
        string $cleanupStatus = 'completed',
        ?string $screenshotError = null,
        ?string $actionReason = null,
        ?string $shellOutput = null,
        array $displays = [['display_id' => '1', 'primary' => true]],
    ): RunnerCommandService {
        $canvas = imagecreatetruecolor(2560, 1600);
        ob_start();
        imagejpeg($canvas);
        $jpeg = (string) ob_get_clean();

        return new class (
            $machine,
            $jpeg,
            $actionStatus,
            $cleanupStatus,
            $screenshotError,
            $actionReason,
            $shellOutput,
            $displays
        ) extends RunnerCommandService {
            /** @var list<array{method: string, path: string, query: mixed, body: mixed}> */
            public array $requests = [];

            /** @var list<string> */
            public array $shells = [];

            private int $captures = 0;

            public function __construct(
                AgentMachine $machine,
                private readonly string $jpeg,
                private readonly string $actionStatus,
                private readonly string $cleanupStatus,
                private readonly ?string $screenshotError,
                private readonly ?string $actionReason,
                private readonly ?string $shellOutput,
                private readonly array $displays,
            ) {
                parent::__construct($machine);
            }

            #[Override]
            public function send(string $type, array $payload, int $timeoutSeconds): array
            {
                if ($type === 'shell.exec') {
                    $this->shells[] = (string) $payload['script'];

                    return ['output_base64' => base64_encode((string) $this->shellOutput)];
                }

                $this->requests[] = $payload;

                $json = $this->answer((string) $payload['path']);

                return ['status' => 200, 'json' => $json, 'body_base64' => null];
            }

            /**
             * @return list<array<string, mixed>>
             */
            public function requestsTo(string $path): array
            {
                return array_values(array_filter(
                    $this->requests,
                    fn (array $request): bool => $request['path'] === $path
                ));
            }

            /**
             * @return array<string, mixed>
             */
            private function answer(string $path): array
            {
                if ($path === '/screenshot/screen') {
                    return ['ok' => true, 'data' => ['displays' => $this->displays]];
                }

                if ($path === '/screenshot/') {
                    if ($this->screenshotError !== null) {
                        $error = ['code' => $this->screenshotError, 'message' => 'Unavailable.'];

                        return ['ok' => false, 'error' => $error];
                    }

                    $this->captures++;

                    return ['ok' => true, 'data' => ['state' => [
                        'header' => ['state_id' => 'state-' . $this->captures],
                        'image' => ['disposition' => 'inline', 'base64' => base64_encode($this->jpeg)],
                        'geometry' => ['image_width_px' => 2560, 'image_height_px' => 1600],
                    ]]];
                }

                return ['ok' => true, 'data' => ['results' => [[
                    'execution' => ['status' => $this->actionStatus],
                    'error' => $this->actionReason !== null
                        ? ['code' => 'visual_focus_precondition_failed', 'message' => $this->actionReason]
                        : null,
                    'cleanup' => ['status' => $this->cleanupStatus],
                ]]]];
            }
        };
    }

    private function user(): Users
    {
        return auth()->user();
    }
}
