<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\OpenCode\Actions\EnsureRepositoryMirrorAction;
use Kanvas\Connectors\OpenCode\Actions\ProvisionCodingSessionAction;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Services\RepoAllowListService;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\PushSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RetryHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\ContinueHarnessCodingJobTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\DispatchHarnessCodingTaskTool;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\DispatchesCodingJobs;
use Tests\Intelligence\Integration\Harness\Fakes\FakeCodingSshClient;
use Tests\TestCase;

#[Group('serial')]
class CodingJobBaseBranchTest extends TestCase
{
    use DatabaseTransactions;
    use DispatchesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testTheJobIsCheckedOutFromTheBranchThePersonNamed(): void
    {
        $this->fakeGitHub();
        $result = $this->dispatch('1.x');

        $this->assertSame('1.x', $result['base_branch']);

        $commands = $this->provision($this->sessionOf($result));

        $this->assertStringContainsString("git clone --branch '1.x'", $commands);
        $this->assertStringNotContainsString("git clone --branch 'development'", $commands);
    }

    public function testWhatRunsWithoutAskingStillComesFromTheRepositorysOwnBranch(): void
    {
        $this->fakeGitHub();

        $commands = $this->provision($this->sessionOf($this->dispatch('1.x')));

        $this->assertStringContainsString('development:.kanvas-setup/', $commands);
        $this->assertStringNotContainsString('1.x:.kanvas-setup/', $commands);
    }

    public function testThePullRequestIsOpenedAgainstTheSameBranch(): void
    {
        $this->fakeGitHub();
        $session = $this->sessionOf($this->dispatch('1.x'));

        new ReflectionMethod(PushSessionAction::class, 'openPullRequest')->invoke(
            new PushSessionAction($session),
            new RepoAllowListService($this->agent)->resolveOrFail('acme/api'),
            'agent/1'
        );

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['base'] === '1.x');
    }

    public function testABranchNameWithSpecialCharactersIsFound(): void
    {
        $this->fakeGitHub();

        $this->assertSame('release/#1', $this->dispatch('release/#1')['base_branch']);
    }

    public function testTheRepositorysOwnBranchStaysProtected(): void
    {
        $this->fakeGitHub();
        $this->agent->set(AgentCustomFieldEnum::ALLOWED_REPOS->value, json_encode([
            ['slug' => 'acme/api', 'url' => 'https://github.com/acme/api.git', 'base_branch' => 'stable'],
        ]));
        $session = $this->sessionOf($this->dispatch('1.x'));
        $session->branch = 'stable';

        $result = new PushSessionAction($session)->execute();

        $this->assertFalse($result['pushed']);
        $this->assertStringContainsString('"stable" is a base or protected branch', $result['error']);
    }

    public function testNoBranchNamedIsTheRepositorysOwn(): void
    {
        $this->fakeGitHub();

        $this->assertSame('development', $this->dispatch(null)['base_branch']);
    }

    public function testABranchThatIsNotThereStartsNothing(): void
    {
        $this->fakeGitHub();

        foreach (['2.x', '../branches/1.x'] as $branch) {
            $result = $this->dispatch($branch);

            $this->assertFalse($result['success']);
            $this->assertStringContainsString('could not be found in acme/api', $result['error']);
        }

        $this->assertFalse(AgentTaskSession::query()->where('agent_id', $this->agent->getId())->exists());
    }

    public function testARetryAndAFollowUpKeepTheBranch(): void
    {
        $this->fakeGitHub();
        $first = $this->dispatch('1.x');
        $failed = $this->sessionOf($first);
        $failed->branch = 'agent/' . $first['job_id'];
        $retry = new RetryHarnessSessionAction($this->end($failed))->execute();

        $this->assertSame('1.x', $retry->baseBranch());

        $this->end($retry);
        $followUp = new ContinueHarnessCodingJobTool($this->agent)($first['job_id'], 'One more fix');

        $this->assertSame('1.x', $this->sessionOf($followUp)->baseBranch());
    }

    public function testAnApprovedPlanIsBuiltFromTheBranchItWasWrittenOn(): void
    {
        $this->fakeGitHub();
        $tool = new DispatchHarnessCodingTaskTool($this->agent);
        $planned = $this->approve($tool(
            task: 'Plan it',
            repository: 'acme/api',
            plan_only: true,
            base_branch: '1.x'
        ));

        $other = $tool(task: 'Build it', approved_plan_of: $planned->task_id, base_branch: 'development');
        $build = $tool(task: 'Build it', approved_plan_of: $planned->task_id);

        $this->assertSame('denied', $other['outcome']);
        $this->assertSame('1.x', $build['base_branch']);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(?string $baseBranch): array
    {
        return new DispatchHarnessCodingTaskTool($this->agent)(
            task: 'Fix the setup',
            repository: 'acme/api',
            base_branch: $baseBranch
        );
    }

    /**
     * Every command sent to the machine while the checkout is prepared and the recipe is read.
     */
    private function provision(AgentTaskSession $session): string
    {
        [$app, $company] = $this->context();
        $action = new ProvisionCodingSessionAction(
            session: $session,
            app: $app,
            company: $company,
            repository: new RepoAllowListService($this->agent)->resolveOrFail('acme/api'),
        );
        $path = EnsureRepositoryMirrorAction::pathFor('/root', $company->getId(), 'acme/api');
        $mirror = 'git --git-dir=' . escapeshellarg($path);
        $ssh = new FakeCodingSshClient([
            'test -d' => 'EXISTS',
            'test -w' => 'WRITABLE',
            'mkdir' => 'EXIT_CODE:0',
            'git' => 'EXIT_CODE:0',
            $mirror . ' rev-parse' => '',
            $mirror . ' for-each-ref' => "refs/heads/development\nrefs/heads/1.x",
        ]);

        new ReflectionMethod($action, 'prepareWorkspace')->invoke(
            $action,
            $ssh,
            '/root',
            '/work'
        );
        new ReflectionMethod($action, 'recipe')->invoke($action, $ssh, '/root');

        return implode("\n", $ssh->commands);
    }

    private function fakeGitHub(): void
    {
        Http::fake([
            'api.github.com/repos/acme/api/branches/1.x' => Http::response(['name' => '1.x', 'protected' => true]),
            'api.github.com/repos/acme/api/branches/development' => Http::response(['name' => 'development']),
            'api.github.com/repos/acme/api/branches/release%2F%231' => Http::response(['name' => 'release/#1']),
            'api.github.com/repos/acme/api/branches/*' => Http::response(['message' => 'Branch not found'], 404),
            'api.github.com/repos/acme/api/pulls*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['html_url' => 'https://github.com/acme/api/pull/13', 'number' => 13], 201)
                : Http::response([]),
            'github.com/acme/api.git/info/refs*' => Http::response(''),
        ]);
    }
}
