<?php

declare(strict_types=1);

namespace Tests\Intelligence\AgentRuntime\Runner;

use App\Http\Middleware\AuthenticateRunnerMachine;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\RegisterUsersAction;
use Kanvas\Auth\DataTransferObject\RegisterInput;
use Kanvas\Connectors\OpenCode\Concerns\ResolvesAgentMachine;
use Kanvas\Connectors\OpenCode\Services\CodingRuntimeVersionService;
use Kanvas\Connectors\OpenCode\Services\CodingWorkspaceService;
use Kanvas\Connectors\OpenCode\Services\HostRuntimeArtifactsService;
use Kanvas\Connectors\OpenCode\SshClient as CodingSshClient;
use Kanvas\Enums\AppEnums;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Events\RunnerCommandQueued;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class RunnerEndpointsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence'];

    public function testLoggedInUserEnrollsAPersonalMachineInTheirCompany(): void
    {
        $response = $this->postJson('/v1/runner/enroll', $this->machineBody('max-mac'))
            ->assertCreated()
            ->assertJsonPath('machine.scope', MachineScopeEnum::PERSONAL->value)
            ->assertJsonPath('machine.runtime', 'host');

        $token = (string) $response->json('token');
        $machine = AgentMachine::findRunnerByToken($token);

        $this->assertNotNull($machine);
        $this->assertSame(MachineNetworkModeEnum::RUNNER, $machine->networkMode());
        $this->assertSame($this->user()->getCurrentCompany()->getId(), (int) $machine->companies_id);
        $this->assertSame($this->user()->getId(), (int) $machine->users_id);
        $this->assertNotSame($token, $machine->runner_token_hash, 'only the hash is stored');
    }

    public function testAdminKeyWithABranchEnrollsACompanyMachineInTheBranchCompany(): void
    {
        $branch = $this->user()->getCurrentCompany()->defaultBranch;

        $this->postJson('/v1/runner/enroll', $this->machineBody('ci-box', os: 'linux'), [
            ...$this->appKeyHeader(),
            AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $branch->uuid,
        ])
            ->assertCreated()
            ->assertJsonPath('machine.scope', MachineScopeEnum::COMPANY->value)
            ->assertJsonPath('machine.runtime', 'container')
            ->assertJsonPath('machine.company.id', $branch->companies_id);
    }

    /**
     * An app key on the request speaks only for the person who holds it; anyone else enrolls only where they are a
     * member.
     */
    public function testAnAppKeyThatIsNotTheCallersCannotEnrollIntoAnotherCompany(): void
    {
        $branch = $this->user()->getCurrentCompany()->defaultBranch;
        $outsider = new RegisterUsersAction(RegisterInput::from([
            'email' => 'outsider-' . fake()->unique()->uuid() . '@example.test',
            'password' => bin2hex(random_bytes(8)),
            'firstname' => 'Out',
            'lastname' => 'Sider',
        ]))->execute();
        // Their own login token beside someone else's key, as a real client sends it. The test's pinned login is
        // dropped so the token is what the guard reads; with no token at all, the key's holder is the caller.
        $token = $outsider->createToken('test')->toArray()['token'];
        auth()->forgetGuards();

        $name = 'intruder-' . fake()->unique()->lexify('??????');

        $this->postJson('/v1/runner/enroll', $this->machineBody($name, os: 'linux'), [
            ...$this->appKeyHeader(),
            AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $branch->uuid,
            'Authorization' => 'Bearer ' . $token,
        ])->assertForbidden();

        $this->assertFalse(
            AgentMachine::query()->where('companies_id', $branch->companies_id)->where('host', $name . '.local')->exists(),
            'Someone else\'s key must not put a machine into a company the caller does not belong to.'
        );
    }

    public function testAdminKeyWithoutABranchIsRefused(): void
    {
        $this->postJson('/v1/runner/enroll', $this->machineBody('ci-box'), $this->appKeyHeader())
            ->assertStatus(422);
    }

    public function testAnAdminKeyHeaderWithoutAValidKeyIsAnOrdinaryLogin(): void
    {
        $branch = $this->user()->getCurrentCompany()->defaultBranch;

        $this->postJson('/v1/runner/enroll', $this->machineBody('no-key-box'), [
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => '',
            AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $branch->uuid,
        ])
            ->assertCreated()
            ->assertJsonPath('machine.scope', MachineScopeEnum::PERSONAL->value);
    }

    public function testHelloStoresWhatTheMachineHasAndMarksItOnline(): void
    {
        [$machine, $token] = $this->enroll();

        $this->postJson('/v1/runner/hello', [
            'hostname' => 'max-mac.local',
            'agent_version' => '0.1.0-beta',
            'capabilities' => ['xcode' => ['installed' => true, 'version' => 'Xcode 17.2']],
        ], $this->machineHeader($token))
            ->assertOk()
            ->assertJsonPath('machine.uuid', $machine->uuid)
            ->assertJsonPath('heartbeat_seconds', 30);

        $machine = $machine->fresh();
        $this->assertTrue($machine->isRunnerOnline());
        $this->assertSame('Xcode 17.2', $machine->runner_capabilities['xcode']['version']);
        $this->assertSame('max-mac.local', $machine->host);
    }

    public function testACopyHeldSinceBeforeTheLastHeartbeatIsNotRefusedAsOffline(): void
    {
        [$machine] = $this->enrollOnline();
        $stale = $machine->replicate();
        $stale->exists = true;
        $stale->id = $machine->getId();
        $stale->last_ping_at = now()->subMinutes(10);

        $stale->assertRunnerOnline();

        $this->assertTrue($stale->isRunnerOnline(), 'Reloaded from the row the heartbeat wrote.');
    }

    public function testHelloOnAMacListsNodeAndOpencodeUnderTheMachinesOwnFolder(): void
    {
        [$machine, $token] = $this->enroll();
        $opencode = CodingRuntimeVersionService::upstreamVersion();

        $response = $this->postJson('/v1/runner/hello', [
            'capabilities' => [],
            'workspace_root' => '/Users/max/.kanvas/',
        ], $this->machineHeader($token))
            ->assertOk()
            ->assertJsonPath('workspace_root', '/Users/max/.kanvas')
            ->assertJsonPath('provision.0.name', 'node')
            ->assertJsonPath('provision.0.sha256', HostRuntimeArtifactsService::NODE_ARCHIVE_SHA256)
            ->assertJsonPath('provision.1.name', 'opencode')
            ->assertJsonPath('provision.1.target', 'bin/opencode-' . $opencode);

        $this->assertCount(2, $response->json('provision'));
        $this->assertSame('/Users/max/.kanvas', $machine->fresh()->workspace_root);
        $this->assertSame('/Users/max/.kanvas', CodingWorkspaceService::rootFor($machine->fresh()));
    }

    public function testALinuxMachineIsGivenNothingToInstallYet(): void
    {
        $token = (string) $this->postJson('/v1/runner/enroll', $this->machineBody('linux-box', 'linux'))
            ->assertCreated()
            ->json('token');

        $this->postJson('/v1/runner/hello', ['capabilities' => []], $this->machineHeader($token))
            ->assertOk()
            ->assertJsonPath('provision', []);
    }

    public function testAWorkspaceRootMustBeAnAbsolutePathWithoutParentSteps(): void
    {
        [, $token] = $this->enroll();

        foreach (['relative/kanvas', '/Users/max/../../etc'] as $root) {
            $this->postJson('/v1/runner/hello', ['workspace_root' => $root], $this->machineHeader($token))
                ->assertStatus(422);
        }
    }

    public function testReadinessWaitsUntilTheMachineHasConnected(): void
    {
        [, $token] = $this->enroll();

        $this->getJson('/v1/runner/readiness', $this->machineHeader($token))->assertStatus(409);
    }

    public function testAnUnknownMachineTokenIsRejected(): void
    {
        $this->postJson('/v1/runner/heartbeat', [], $this->machineHeader('kam_not-a-real-token'))
            ->assertUnauthorized();
    }

    public function testACommandReachesTheMachineOnceAndItsResultReachesTheCaller(): void
    {
        Event::fake([RunnerCommandQueued::class]);
        [$machine, $token] = $this->enrollOnline();
        $commands = new RunnerCommandService($machine);

        $id = $commands->queue('shell.exec', ['script' => 'uname'], 30);
        Event::assertDispatched(RunnerCommandQueued::class);

        $this->getJson('/v1/runner/commands', $this->machineHeader($token))
            ->assertOk()
            ->assertJsonPath('commands.0.id', $id)
            ->assertJsonPath('commands.0.type', 'shell.exec')
            ->assertJsonPath('commands.0.payload.script', 'uname');

        $this->getJson('/v1/runner/commands', $this->machineHeader($token))
            ->assertOk()
            ->assertJsonCount(0, 'commands');

        $this->postJson('/v1/runner/results/' . $id, [
            'ok' => true,
            'data' => ['exit_code' => 0, 'output_base64' => base64_encode("Darwin\n")],
        ], $this->machineHeader($token))->assertNoContent();

        $result = $commands->await($id, 2);
        $this->assertTrue($result['ok']);
        $this->assertSame("Darwin\n", base64_decode($result['data']['output_base64']));
    }

    public function testALongLivedClientSeesHeartbeatsThatLandedAfterItWasBuilt(): void
    {
        Event::fake([RunnerCommandQueued::class]);
        [$machine] = $this->enrollOnline();
        $staleCopy = clone $machine;
        $staleCopy->last_ping_at = now()->subMinutes(5)->toDateTimeString();

        $id = new RunnerCommandService($staleCopy)->queue('shell.exec', ['script' => 'true'], 30);

        $this->assertNotSame('', $id);
    }

    public function testStreamedChunksReachTheCallerInOrderBeforeTheResult(): void
    {
        Event::fake([RunnerCommandQueued::class]);
        [$machine, $token] = $this->enrollOnline();
        $commands = new RunnerCommandService($machine);
        $id = $commands->queue('shell.exec', ['script' => 'curl ...', 'stream' => true], 30);

        foreach (['first ', 'second'] as $piece) {
            $this->postJson('/v1/runner/results/' . $id . '/chunks', ['chunk_base64' => base64_encode($piece)], $this->machineHeader($token))
                ->assertNoContent();
        }
        $this->postJson('/v1/runner/results/' . $id, ['ok' => true, 'data' => ['output_base64' => '']], $this->machineHeader($token))
            ->assertNoContent();

        $this->assertSame('first ', base64_decode($commands->await($id, 2)['chunk']));
        $this->assertSame('second', base64_decode($commands->await($id, 2)['chunk']));
        $this->assertTrue($commands->await($id, 2)['ok']);
    }

    public function testAChunkForACommandNobodyWaitsOnIsRefusedSoTheAgentStopsIt(): void
    {
        [, $token] = $this->enrollOnline();

        $this->postJson('/v1/runner/results/01GONE/chunks', ['chunk_base64' => base64_encode('late')], $this->machineHeader($token))
            ->assertNotFound();
    }

    public function testARevokedMachineIsCutOff(): void
    {
        [$machine, $token] = $this->enrollOnline();

        $this->graphQL(
            'mutation ($id: ID!) { agentRuntimeRevokeMachine(machine_id: $id) { id is_connected is_active } }',
            ['id' => $machine->getId()]
        )
            ->assertJsonPath('data.agentRuntimeRevokeMachine.is_connected', false)
            ->assertJsonPath('data.agentRuntimeRevokeMachine.is_active', false);

        $this->postJson('/v1/runner/heartbeat', [], $this->machineHeader($token))->assertUnauthorized();
    }

    public function testAMachineCannotAnswerAnotherMachinesCommand(): void
    {
        Event::fake([RunnerCommandQueued::class]);
        [$machine] = $this->enrollOnline();
        [, $otherToken] = $this->enrollOnline();

        $id = new RunnerCommandService($machine)->queue('agent.ping', [], 30);

        $this->postJson('/v1/runner/results/' . $id, ['ok' => true], $this->machineHeader($otherToken))
            ->assertNotFound();
    }

    public function testAMachineMayOnlyListenOnItsOwnChannel(): void
    {
        [, $token] = $this->enrollOnline();

        $this->postJson('/v1/runner/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-runner-machine.someone-else',
        ], $this->machineHeader($token))->assertForbidden();
    }

    public function testAnOfflineRunnerFailsFastInsteadOfWaiting(): void
    {
        [$machine] = $this->enroll();

        $this->expectException(AgentRuntimeUnreachableException::class);
        CodingSshClient::fromMachine($machine);
    }

    public function testAnOnlineRunnerGetsAClientWithoutSsh(): void
    {
        [$machine] = $this->enrollOnline();

        $this->assertInstanceOf(CodingSshClient::class, CodingSshClient::fromMachine($machine));
    }

    public function testAPersonalMachineIsNeverPickedAsAnyMachineOfTheCompany(): void
    {
        [$personal] = $this->enrollOnline();
        $resolver = new class () {
            use ResolvesAgentMachine;

            public function pick(Apps $app, $company): ?AgentMachine
            {
                return $this->firstActiveMachine($app, $company);
            }
        };

        $picked = $resolver->pick(app(Apps::class), $this->user()->getCurrentCompany());

        $this->assertNotSame($personal->getId(), $picked?->getId());
    }

    /**
     * @return array{0: AgentMachine, 1: string}
     */
    private function enroll(): array
    {
        $token = (string) $this->postJson('/v1/runner/enroll', $this->machineBody('test-mac'))
            ->assertCreated()
            ->json('token');

        return [AgentMachine::findRunnerByToken($token), $token];
    }

    /**
     * @return array{0: AgentMachine, 1: string}
     */
    private function enrollOnline(): array
    {
        [, $token] = $this->enroll();
        $this->postJson('/v1/runner/hello', ['capabilities' => []], $this->machineHeader($token))->assertOk();

        return [AgentMachine::findRunnerByToken($token), $token];
    }

    /**
     * @return array<string, string>
     */
    private function machineBody(string $name, string $os = 'darwin'): array
    {
        return ['name' => $name, 'hostname' => $name . '.local', 'os' => $os, 'arch' => 'arm64', 'agent_version' => '0.1.0-beta'];
    }

    /**
     * @return array<string, string>
     */
    private function machineHeader(string $token): array
    {
        return [AuthenticateRunnerMachine::HEADER => $token];
    }

    /**
     * @return array<string, string>
     */
    private function appKeyHeader(): array
    {
        return [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => app(Apps::class)->keys()->first()->client_secret_id];
    }

    private function user(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }
}
