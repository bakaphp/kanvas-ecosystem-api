<?php

declare(strict_types=1);

namespace Tests\Intelligence\AgentRuntime\Runner;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Connectors\OpenCode\DataTransferObject\AgentBrowser;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Services\CodingHostToolsService;
use Kanvas\Connectors\OpenCode\Services\CodingRecipe;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Actions\AssignMachineOwnerAction;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Machines\OperatorAgent;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\RunOnMachineTool;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Override;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

final class AgentOwnedMachineTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testTheOwnerRunsItsScriptAndNothingIsLeftBehind(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($agent);
        $commands = $this->fakeCommands($machine, "42\n");

        $result = new RunOnMachineTool($agent, $commands)('print(6 * 7)', 'python3');

        $this->assertTrue($result['success']);
        $this->assertSame("42\n", $result['output']);
        $this->assertSame('print(6 * 7)', array_values($commands->files)[0]);
        $this->assertStringStartsWith(
            '~/.kanvas/agents/' . $agent->getId() . '/tools/.run-',
            array_key_first($commands->files)
        );
        $this->assertStringContainsString("&& python3 './.run-", $commands->scripts[0]);
        $this->assertStringContainsString('rm -f', $commands->scripts[0]);

        $recorded = Event::query()
            ->where('event_type', RunOnMachineTool::LEDGER_EVENT)
            ->where('source_entity_id', $machine->getId())
            ->firstOrFail();
        $this->assertSame('print(6 * 7)', $recorded->payload['script']);
    }

    public function testASavedScriptIsKept(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $commands = $this->fakeCommands($this->machine($agent), 'ok');

        $result = new RunOnMachineTool($agent, $commands)('echo ok', save_as: 'hello.sh');

        $this->assertSame('~/.kanvas/agents/' . $agent->getId() . '/tools/hello.sh', $result['saved_as']);
        $this->assertStringContainsString("' './hello.sh' && bash './.run-", $commands->scripts[0]);

        $outside = new RunOnMachineTool($agent, $commands)('echo ok', save_as: '../../../.zshrc');
        $this->assertFalse($outside['success']);
        $this->assertCount(1, $commands->files);
    }

    public function testAFailingScriptComesBackWithItsOutputToFix(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $commands = $this->fakeCommands($this->machine($agent), 'NameError: x', 1);

        $result = new RunOnMachineTool($agent, $commands)('print(x)', 'python3');

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_args', $result['outcome']);
        $this->assertSame(1, $result['exit_code']);
        $this->assertSame('NameError: x', $result['output']);
    }

    public function testAScriptStoppedAtTheTimeLimitIsSaidToPossiblyWaitOnAPermission(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $commands = $this->fakeCommands($this->machine($agent), '', -1, timedOut: true);

        $result = new RunOnMachineTool($agent, $commands)('find ~ -size +1M');

        $this->assertSame('timeout', $result['outcome']);
        $this->assertStringContainsString('permission pop-up', (string) json_encode($result));
    }

    public function testAnAgentThatOwnsNoMachineRunsNothing(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($this->agentOf(new OperatorAgent()));
        $commands = $this->fakeCommands($machine, '');

        $result = new RunOnMachineTool($agent, $commands)('whoami');

        $this->assertSame('denied', $result['outcome']);
        $this->assertSame([], $commands->scripts);
    }

    public function testOnlyAnOwnerIsGivenTheToolAndToldAboutIt(): void
    {
        foreach ([new OperatorAgent(), new SelfHostedProgrammingAgent()] as $handler) {
            $agent = $this->agentOf($handler);
            $handler->setConfiguration($agent, user: $this->context()[2]);

            $this->assertNotContains('run_on_machine', $this->toolNames($handler));
            $this->assertNotContains('attach_machine_file', $this->toolNames($handler));
            $this->assertStringNotContainsString('YOUR OWN COMPUTER:', $handler->instructions());

            $this->machine($agent);

            $this->assertContains('run_on_machine', $this->toolNames($handler));
            $this->assertContains('attach_machine_file', $this->toolNames($handler));
            $this->assertStringContainsString('YOUR OWN COMPUTER:', $handler->instructions());
        }
    }

    public function testAnAdministratorAccountIsRefusedUnlessAccepted(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine();
        $commands = $this->fakeCommands($machine, "account:jane\ngroups:staff admin everyone\nsudo:no\n");

        try {
            new AssignMachineOwnerAction($machine, $agent, commands: $commands)->execute();
            $this->fail('an administrator account must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('jane', $e->getMessage());
        }

        $this->assertNull(AgentMachine::ownedBy($agent));

        new AssignMachineOwnerAction(
            machine: $machine,
            agent: $agent,
            acceptAdminAccount: true,
            commands: $commands,
        )->execute();

        $this->assertSame($machine->getId(), AgentMachine::ownedBy($agent)?->getId());
    }

    public function testAnAccountThatCannotBeReadOrHasSudoIsRefused(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine();

        foreach (["id: not found\nid: not found\n", "account:bot\ngroups:staff\nsudo:yes\n"] as $probe) {
            try {
                new AssignMachineOwnerAction(
                    $machine,
                    $agent,
                    commands: $this->fakeCommands($machine, $probe)
                )->execute();
                $this->fail('this account must be refused: ' . $probe);
            } catch (ValidationException) {
                $this->assertNull(AgentMachine::ownedBy($agent));
            }
        }
    }

    public function testAMachineThatIsOfflineReadsAsAFailureNotAsBadInput(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($agent);
        $machine->is_connected = false;
        $machine->saveOrFail();

        $result = new RunOnMachineTool($agent)('whoami');

        $this->assertSame('provider_error', $result['outcome']);
        $this->assertStringContainsString('offline', $result['error']);
    }

    public function testAMachineThatIsOffIsNotAssignedAndANewOneReplacesIt(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $old = $this->machine($agent);
        $old->is_active = false;
        $old->saveOrFail();
        $probe = "account:bot\ngroups:staff\nsudo:no\n";

        try {
            new AssignMachineOwnerAction($old, $agent, commands: $this->fakeCommands($old, $probe))->execute();
            $this->fail('a machine that is off must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('turned off', $e->getMessage());
        }

        $new = $this->machine();
        new AssignMachineOwnerAction($new, $agent, commands: $this->fakeCommands($new, $probe))->execute();

        $this->assertFalse($old->isOwnedBy($agent));
        $this->assertTrue($new->isOwnedBy($agent));
    }

    public function testCredentialsInAScriptAreNotRecorded(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($agent);
        $script = <<<'SH'
            curl -H "Authorization: Bearer abc123def456" https://bot:hunter2x@example.com/files
            export API_KEY="k-998877665544"
            deploy --password correcthorse
            echo done
            SH;

        new RunOnMachineTool($agent, $this->fakeCommands($machine, 'done'))($script);

        $recorded = Event::query()
            ->where('event_type', RunOnMachineTool::LEDGER_EVENT)
            ->where('source_entity_id', $machine->getId())
            ->firstOrFail()
            ->payload['script'];

        foreach (['abc123def456', 'hunter2x', 'k-998877665544', 'correcthorse'] as $secret) {
            $this->assertStringNotContainsString($secret, $recorded);
        }

        $this->assertStringContainsString('example.com/files', $recorded);
        $this->assertStringContainsString('echo done', $recorded);
    }

    public function testTwoAgentsShareAMachineAndItIsTakenBackFromOne(): void
    {
        $engineer = $this->agentOf(new SelfHostedProgrammingAgent());
        $operator = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($engineer);

        new AssignMachineOwnerAction(
            $machine,
            $operator,
            commands: $this->fakeCommands($machine, "account:agent\ngroups:staff\nsudo:no\n")
        )->execute();

        $this->assertTrue($machine->isOwnedBy($engineer));
        $this->assertTrue($machine->isOwnedBy($operator));

        $this->artisan('kanvas:coding:machine-owner', [
            '--machine' => $machine->getId(),
            '--agent' => $operator->getId(),
            '--off' => true,
        ])->assertSuccessful();

        $this->assertTrue($machine->isOwnedBy($engineer));
        $this->assertFalse($machine->isOwnedBy($operator));
    }

    public function testAnAgentHasOneMachine(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $this->machine($agent);
        $second = $this->machine();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already owns');

        new AssignMachineOwnerAction(
            $second,
            $agent,
            commands: $this->fakeCommands($second, "account:agent\ngroups:staff\nsudo:no\n")
        )->execute();
    }

    public function testTakingTheMachineBackClosesItsShell(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($agent);
        $agent->set(AgentCustomFieldEnum::MACHINE_ID->value, $machine->getId());

        $this->artisan('kanvas:coding:machine-owner', ['--machine' => $machine->getId(), '--off' => true])
            ->assertSuccessful();

        $this->assertEmpty(Agent::query()->find($agent->getId())->get(AgentCustomFieldEnum::MACHINE_ID->value));

        $this->assertNull(AgentMachine::ownedBy($agent));
        $this->assertTrue(
            Event::query()
                ->where('event_type', 'machine.owner_removed')
                ->where('source_entity_id', $machine->getId())
                ->exists()
        );
    }

    public function testAMachineThatWasTurnedOffIsNobodysToRunOn(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine($agent);
        $this->assertTrue($machine->isOwnedBy($agent));

        $machine->is_active = false;
        $machine->saveOrFail();

        $this->assertFalse($machine->isOwnedBy($agent));
        $this->assertNull(AgentMachine::ownedBy($agent));
    }

    public function testTheCommandDoesNotGiveAwayAPersonsComputerWithoutAsking(): void
    {
        $agent = $this->agentOf(new OperatorAgent());
        $machine = $this->machine(scope: MachineScopeEnum::PERSONAL);

        $this->artisan('kanvas:coding:machine-owner', ['--machine' => $machine->getId(), '--agent' => $agent->getId()])
            ->expectsConfirmation(
                $machine->name . ' was enrolled as a person\'s own computer. Give it to ' . $agent->name . '?',
                'no'
            )
            ->assertFailed();

        $this->assertNull(AgentMachine::ownedBy($agent));
        $this->assertNull($agent->get(AgentCustomFieldEnum::MACHINE_ID->value));
    }

    public function testACodingJobHasAnOpenShellOnlyOnTheAgentsOwnMachine(): void
    {
        [$app] = $this->context();
        $own = new SessionConfigBuilder($app, ownsMachine: true);

        foreach (['sw_vers', 'python3 fix.py', 'curl https://example.com', 'bash run.sh', 'sudo ls'] as $command) {
            $this->assertTrue($own->shellRules()->allows($command), $command);
            $this->assertFalse(new SessionConfigBuilder($app)->shellRules()->allows($command), $command);
        }

        $refused = [
            'git push origin main',
            'git -C . push origin main',
            'gh pr merge 1',
            'gh --repo owner/repo pr merge 1',
        ];

        foreach ($refused as $command) {
            $this->assertFalse($own->shellRules()->allows($command), $command);
        }

        $this->assertSame('allow', $own->toArray()['permission']['external_directory']);

        $withStoreTools = new SessionConfigBuilder(
            $app,
            hostTools: [CodingHostToolsService::APP_STORE_CONNECT],
            ownsMachine: true
        );
        $this->assertFalse($withStoreTools->shellRules()->allows('asc auth login'));
        $this->assertTrue($withStoreTools->shellRules()->allows('sw_vers'));
    }

    public function testAPlanRunAndABrowserJobKeepTheShortListOnAnOwnMachine(): void
    {
        [$app] = $this->context();
        $plan = new SessionConfigBuilder($app, planOnly: true, ownsMachine: true);
        $browser = new SessionConfigBuilder(
            $app,
            mcpServers: [AgentBrowser::SERVER_NAME => ['type' => 'local']],
            ownsMachine: true
        );

        foreach ([$plan, $browser] as $config) {
            $this->assertFalse($config->shellRules()->allows('curl https://example.com'));
            $this->assertSame('deny', $config->toArray()['permission']['webfetch']);
        }
    }

    public function testTheCodingAgentIsToldTheMachineIsItsOwnAndWhereScriptsGo(): void
    {
        [$app] = $this->context();
        $agent = $this->agentOf(new SelfHostedProgrammingAgent());

        $document = new SessionContextBuilder(
            $agent,
            recipe: new CodingRecipe(true),
            shellRules: new SessionConfigBuilder($app, ownsMachine: true)->shellRules()
        )->agentDocument();

        $this->assertStringContainsString('## Your machine', $document);
        $this->assertStringContainsString('~/.kanvas/agents/' . $agent->getId() . '/tools', $document);
        $this->assertStringContainsString('`git push*`', $document);
        $this->assertStringNotContainsString('## Your shell', $document);
        $this->assertStringContainsString('## Running this project', $document);
        $this->assertStringNotContainsString('asks a person first', $document);
    }

    /**
     * @return list<string>
     */
    private function toolNames(SystemUserAgent $handler): array
    {
        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);

        return array_values(array_map(fn (object $tool): string => $tool->getName(), $tools));
    }

    private function agentOf(SystemUserAgent $handler): Agent
    {
        [$app, $company, $user] = $this->context();
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => $handler::class,
        ]);

        return $this->makeAgent($app, $company, $user, ['agent_type_id' => $type->getId()]);
    }

    private function machine(
        ?Agent $owner = null,
        MachineScopeEnum $scope = MachineScopeEnum::COMPANY
    ): AgentMachine {
        [$app, $company, $user] = $this->context();

        $machine = new AgentMachine();
        $machine->apps_id = $app->getId();
        $machine->companies_id = $company->getId();
        $machine->users_id = $user->getId();
        $machine->scope = $scope->value;
        $machine->name = 'studio-mac';
        $machine->slug = 'studio-mac-' . uniqid();
        $machine->host = 'studio-mac.local';
        $machine->ssh_user = '';
        $machine->ssh_private_key = '';
        $machine->network_mode = MachineNetworkModeEnum::RUNNER->value;
        $machine->runtime = 'host';
        $machine->is_active = true;
        $machine->is_connected = true;
        $machine->last_ping_at = now()->toDateTimeString();
        $machine->saveOrFail();

        if ($owner !== null) {
            $owner->own_machine_id = $machine->getId();
            $owner->saveOrFail();
        }

        return $machine;
    }

    private function fakeCommands(
        AgentMachine $machine,
        string $output,
        int $exitCode = 0,
        bool $timedOut = false
    ): RunnerCommandService {
        return new class ($machine, $output, $exitCode, $timedOut) extends RunnerCommandService {
            /** @var list<string> */
            public array $scripts = [];

            /** @var array<string, string> */
            public array $files = [];

            public function __construct(
                AgentMachine $machine,
                private readonly string $output,
                private readonly int $exitCode,
                private readonly bool $timedOut,
            ) {
                parent::__construct($machine);
            }

            #[Override]
            public function writeFile(string $path, string $content): void
            {
                $this->files[$path] = $content;
            }

            #[Override]
            public function send(string $type, array $payload, int $timeoutSeconds): array
            {
                $this->scripts[] = $payload['script'];

                return [
                    'exit_code' => $this->exitCode,
                    'output_base64' => base64_encode($this->output),
                    'timed_out' => $this->timedOut,
                ];
            }
        };
    }
}
