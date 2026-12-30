<?php

declare(strict_types=1);

namespace Tests\Intelligence\AgentRuntime\Runner;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\AgentRuntime\Support\AgentFileTypes;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\AttachMachineFileTool;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Override;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

/** The machine is a real shell on a home folder of its own, so the scripts are run and not only compared. */
final class AttachMachineFileTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private string $home;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->home = (string) realpath(sys_get_temp_dir()) . '/kanvas-home-' . uniqid();
        File::makeDirectory($this->home . '/campaign', recursive: true);
    }

    #[Override]
    protected function tearDown(): void
    {
        File::deleteDirectory($this->home);

        parent::tearDown();
    }

    public function testAFinishedVideoReachesTheTaskWhole(): void
    {
        [$agent, $machine, $task] = $this->ownedMachine();
        $video = random_bytes(9 * 1024 * 1024);
        file_put_contents($this->home . '/campaign/final cut.mp4', $video);
        $commands = $this->shellOn($machine);

        $result = new AttachMachineFileTool($agent, $commands)('~/campaign/final cut.mp4', $task->getId());

        $this->assertTrue($result['success'], (string) json_encode($result));
        $this->assertSame(strlen($video), $result['bytes']);
        $this->assertSame($result['filesystem_id'], $task->files()->first()?->getId());
        $this->assertNotEmpty($result['file_url']);
        $this->assertSame(hash('sha256', $video), hash('sha256', implode('', $commands->read)));
        $this->assertCount(2, $commands->read);
        $this->assertSame([], glob($this->home . '/.kanvas/agents/*/tools/.out-*'));
        $this->assertFileExists($this->home . '/campaign/final cut.mp4');
        $this->assertTrue(
            Event::query()
                ->where('event_type', AttachMachineFileTool::LEDGER_EVENT)
                ->where('source_entity_id', $machine->getId())
                ->exists()
        );
    }

    public function testWithNoTaskTheAgentStillGetsTheLink(): void
    {
        [$agent, $machine] = $this->ownedMachine();
        file_put_contents($this->home . '/campaign/report.md', '# Done');

        $result = new AttachMachineFileTool($agent, $this->shellOn($machine))($this->home . '/campaign/report.md');

        $this->assertTrue($result['success'], (string) json_encode($result));
        $this->assertNotEmpty($result['file_url']);
    }

    public function testPrivateFilesNeverLeaveTheMachine(): void
    {
        [$agent, $machine, $task] = $this->ownedMachine();
        $files = [
            '.ssh/notes.txt',
            'Library/Application Support/Chrome/profile.json',
            'campaign/client_secret.json',
            'credentials/session.json',
            'campaign/.env',
            'campaign/key.pem',
        ];

        foreach ($files as $file) {
            File::ensureDirectoryExists(dirname($this->home . '/' . $file));
            file_put_contents($this->home . '/' . $file, 'private');
        }

        symlink($this->home . '/.ssh/notes.txt', $this->home . '/campaign/harmless.txt');

        foreach ([...$files, 'campaign/harmless.txt'] as $file) {
            $commands = $this->shellOn($machine);
            $result = new AttachMachineFileTool($agent, $commands)('~/' . $file, $task->getId());

            $this->assertSame('invalid_args', $result['outcome'], $file);
            $this->assertSame([], $commands->read, $file);
        }

        $this->assertSame(0, $task->files()->count());
    }

    public function testAFileInTheAgentsOwnToolsFolderIsNotPrivate(): void
    {
        [$agent, $machine, $task] = $this->ownedMachine();
        $tools = $this->home . '/.kanvas/agents/' . $agent->getId() . '/tools';
        File::makeDirectory($tools, recursive: true);
        file_put_contents($tools . '/result.csv', 'a,b');

        $result = new AttachMachineFileTool($agent, $this->shellOn($machine))(
            '~/.kanvas/agents/' . $agent->getId() . '/tools/result.csv',
            $task->getId()
        );

        $this->assertTrue($result['success'], (string) json_encode($result));
    }

    public function testAMissingEmptyOrTooBigFileIsRefusedWithTheReason(): void
    {
        [$agent, $machine, $task] = $this->ownedMachine();
        touch($this->home . '/campaign/empty.mp4');
        $big = fopen($this->home . '/campaign/big.mp4', 'w');
        ftruncate($big, AgentFileTypes::MAX_BYTES + 1);
        fclose($big);

        foreach (['missing' => 'no file', 'empty' => 'empty', 'big' => 'limit is 50 MB'] as $name => $reason) {
            $commands = $this->shellOn($machine);
            $result = new AttachMachineFileTool($agent, $commands)(
                '~/campaign/' . $name . '.mp4',
                $task->getId()
            );

            $this->assertFalse($result['success']);
            $this->assertStringContainsString($reason, $result['error']);
            $this->assertSame([], $commands->read);
        }
    }

    public function testATaskOfAnotherCompanyIsNotFoundAndNothingIsCopied(): void
    {
        [$agent, $machine, $task] = $this->ownedMachine();
        file_put_contents($this->home . '/campaign/final.mp4', 'video');
        $task->companies_id = Companies::factory()->create()->getId();
        $task->saveOrFail();
        $commands = $this->shellOn($machine);

        $result = new AttachMachineFileTool($agent, $commands)('~/campaign/final.mp4', $task->getId());

        $this->assertSame('not_found', $result['outcome']);
        $this->assertFalse($result['success']);
        $this->assertSame([], $commands->read);
    }

    public function testAnAgentThatOwnsNoMachineSendsNothing(): void
    {
        [, $machine, $task] = $this->ownedMachine();
        [$app, $company, $user] = $this->context();
        $commands = $this->shellOn($machine);

        $result = new AttachMachineFileTool($this->makeAgent($app, $company, $user), $commands)(
            '~/campaign/final.mp4',
            $task->getId()
        );

        $this->assertSame('denied', $result['outcome']);
        $this->assertSame([], $commands->read);
    }

    public function testAnOfflineMachineReadsAsAFailure(): void
    {
        [$agent, $machine, $task] = $this->ownedMachine();
        $machine->is_connected = false;
        $machine->saveOrFail();

        $result = new AttachMachineFileTool($agent)('~/campaign/final.mp4', $task->getId());

        $this->assertSame('provider_error', $result['outcome']);
        $this->assertStringContainsString('offline', $result['error']);
    }

    /**
     * @return array{0: Agent, 1: AgentMachine, 2: Task}
     */
    private function ownedMachine(): array
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $machine = new AgentMachine();
        $machine->apps_id = $app->getId();
        $machine->companies_id = $company->getId();
        $machine->users_id = $user->getId();
        $machine->scope = MachineScopeEnum::COMPANY->value;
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
        $agent->own_machine_id = $machine->getId();
        $agent->saveOrFail();

        $plan = Plan::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'agent_id' => $agent->getId(),
            'plan_type' => 'test',
            'title' => 'Make the ad',
            'status' => PlanStatusEnum::ACTIVE->value,
        ]);
        $task = Task::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'plan_id' => $plan->getId(),
            'agent_id' => $agent->getId(),
            'title' => 'Join the clips',
            'sequence' => 1,
            'status' => TaskStatusEnum::IN_PROGRESS->value,
        ]);

        return [$agent, $machine, $task];
    }

    private function shellOn(AgentMachine $machine): RunnerCommandService
    {
        return new class ($machine, $this->home) extends RunnerCommandService {
            /** @var list<string> */
            public array $read = [];

            public function __construct(
                AgentMachine $machine,
                private readonly string $home,
            ) {
                parent::__construct($machine);
            }

            #[Override]
            public function writeFile(string $path, string $content): void
            {
                File::ensureDirectoryExists(dirname($this->local($path)));
                file_put_contents($this->local($path), $content);
            }

            #[Override]
            public function readFile(string $path): string
            {
                return $this->read[] = (string) file_get_contents($this->local($path));
            }

            #[Override]
            public function send(string $type, array $payload, int $timeoutSeconds): array
            {
                $run = Process::env(['HOME' => $this->home])->run(['bash', '-c', $payload['script']]);

                return [
                    'exit_code' => $run->exitCode(),
                    'output_base64' => base64_encode($run->output() . $run->errorOutput()),
                ];
            }

            private function local(string $path): string
            {
                return str_replace('~', $this->home, $path);
            }
        };
    }
}
