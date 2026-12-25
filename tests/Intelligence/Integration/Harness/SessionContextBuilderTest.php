<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Baka\Contracts\CompanyInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\DataTransferObject\CodingRepository;
use Kanvas\Connectors\OpenCode\Services\CodingHostToolsService;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

class SessionContextBuilderTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testContextDocumentIsNullWhenThereIsNothingToSay(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $this->assertNull(new SessionContextBuilder($agent)->contextDocument());
    }

    public function testContextDocumentCarriesEveryHandoffTheAgentLeftBehind(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $this->seedCompletedSession($app, $company, $agent, 'The queue worker needs the app rebound');
        $this->seedCompletedSession($app, $company, $agent, 'Migrations run on the intelligence connection');

        $document = new SessionContextBuilder($agent)->contextDocument();

        $this->assertNotNull($document);
        $this->assertStringContainsString('The queue worker needs the app rebound', $document);
        $this->assertStringContainsString('Migrations run on the intelligence connection', $document);
    }

    /**
     * The guard against confidently-wrong advice: what an agent learned in another codebase is usually
     * wrong here, so a handoff from a different repository must not reach this session's context.
     */
    public function testHandoffsFromAnotherRepositoryAreNeverIncluded(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $this->seedCompletedSession($app, $company, $agent, 'Widgets uses pnpm, not npm', 'widgets');
        $this->seedCompletedSession($app, $company, $agent, 'Gadgets has no test suite at all', 'gadgets');

        $document = new SessionContextBuilder($agent, $this->repository())->contextDocument();

        $this->assertNotNull($document);
        $this->assertStringContainsString('Widgets uses pnpm, not npm', $document);
        $this->assertStringNotContainsString('Gadgets has no test suite at all', $document);
    }

    public function testContextDocumentCarriesTheRepositoryRules(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $rules = 'Every migration goes on the intelligence connection.';
        $document = new SessionContextBuilder($agent, $this->repository($rules))->contextDocument();

        $this->assertNotNull($document);
        $this->assertStringContainsString($rules, $document);
        $this->assertStringContainsString('widgets', $document);
    }

    public function testAgentDocumentListsTheCommandsTheShellAllows(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $document = new SessionContextBuilder(
            $agent,
            shellRules: new SessionConfigBuilder($app)->shellRules()
        )->agentDocument();

        $this->assertStringContainsString('## Your shell', $document);
        $this->assertStringContainsString('`hostname`', $document);
        $this->assertStringContainsString('Run one command per call', $document);
        $this->assertStringNotContainsString('## Your shell', new SessionContextBuilder($agent)->agentDocument());
    }

    public function testAgentDocumentNamesTheAgentAndStatesTheRulesOfEngagement(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $document = new SessionContextBuilder($agent)->agentDocument();

        $this->assertStringContainsString($agent->name, $document);
        $this->assertStringContainsString('## Rules of engagement', $document);
        $this->assertStringContainsString('You cannot push, commit to a remote, or open a pull request', $document);
        $this->assertStringContainsString('Never print, echo or otherwise reveal credentials', $document);

        // A brief that also asks for a commit, a push or a PR must not stop the worker doing the part
        // that IS its job. Told to do four things and forbidden three, it answered in prose and wrote
        // nothing — twice, at real cost.
        $this->assertStringContainsString('IGNORE those parts and do the file changes', $document);
        $this->assertStringContainsString('EDIT THE FILES', $document);
    }

    /**
     * The orchestrator's persona must never reach the worker.
     *
     * `role` and the type's `soul` say "you delegate coding work… you are accountable for describing it
     * and reporting back what changed". Given to the agent that is supposed to DO the work, it did as
     * it was told: wrote the file's contents into its reply, claimed the file existed, and changed
     * nothing. Two paid jobs produced an empty diff.
     */
    public function testAgentDocumentDoesNotHandTheWorkerTheOrchestratorsPersona(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user, [
            'role' => 'You delegate coding work to a runtime Kanvas operates.',
        ]);

        $document = new SessionContextBuilder($agent)->agentDocument();

        $this->assertStringNotContainsString('You delegate coding work', $document);
        $this->assertStringContainsString('You edit files yourself', $document);
    }

    public function testXcodeHostToolsAddTheSimulatorParagraph(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $document = new SessionContextBuilder(
            $agent,
            hostTools: ['xcode'],
            simulatorName: 'Kanvas-01a1a8a5',
            packagerPort: 8114,
        )->agentDocument();

        $this->assertStringContainsString('## Xcode and the Simulator', $document);
        $this->assertStringContainsString('xcrun simctl create "Kanvas-01a1a8a5"', $document);
        $this->assertStringContainsString('never `booted`', $document);
        $this->assertStringContainsString('.kanvas/shots/', $document);
        $this->assertStringContainsString('CODE_SIGNING_ALLOWED=NO', $document);
        $this->assertStringContainsString('run:ios --device', $document);
        $this->assertStringContainsString("Run the scheme's tests before handing off", $document);
        $this->assertStringContainsString('xcrun simctl shutdown "Kanvas-01a1a8a5"', $document);
        $this->assertStringContainsString('open -a "Device Hub"', $document);
        $this->assertStringContainsString('nohup npx expo start --port 8114 > .kanvas/logs/metro.log 2>&1 & echo $! > .kanvas/logs/metro.pid', $document);
        $this->assertStringContainsString('per-command time limit', $document);
        $this->assertStringContainsString('Kanvas stops', $document);
        $this->assertStringNotContainsString('pkill', $document);
        $this->assertStringNotContainsString('8081', $document);
    }

    public function testNoHostToolsLeavesTheDocumentUnchanged(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $document = new SessionContextBuilder($agent)->agentDocument();

        $this->assertStringNotContainsString('Simulator', $document);
        $this->assertStringNotContainsString('App Store Connect', $document);
    }

    public function testAppStoreConnectAddsItsOwnParagraph(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        $document = new SessionContextBuilder($agent, hostTools: ['asc'])->agentDocument();

        $this->assertStringContainsString('## App Store Connect', $document);
        $this->assertStringContainsString('`asc …`', $document);
        $this->assertStringContainsString('list before you create', $document);
        $this->assertStringContainsString('`asc web` and `asc auth` are not available to you', $document);
        $this->assertStringNotContainsString('## Xcode and the Simulator', $document);
    }

    public function testTheSimulatorNameComesFromTheSessionTheWayProvisionBuildsIt(): void
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);
        $session = new AgentTaskSession();
        $session->id = 4514;

        $document = new SessionContextBuilder(
            $agent,
            hostTools: ['xcode'],
            simulatorName: CodingHostToolsService::simulatorNameFor($session),
        )->agentDocument();

        $this->assertStringContainsString('"Kanvas-4514"', $document);
    }

    private function repository(?string $rules = null): CodingRepository
    {
        return new CodingRepository(
            slug: 'widgets',
            cloneUrl: 'https://git.example.test/acme/widgets.git',
            rules: $rules,
        );
    }

    private function seedCompletedSession(
        Apps $app,
        CompanyInterface $company,
        Agent $agent,
        string $handoff,
        ?string $repoSlug = null
    ): AgentTaskSession {
        $session = new AgentTaskSession();
        $session->apps_id = $app->getId();
        $session->companies_id = $company->getId();
        $session->agent_id = $agent->getId();
        // No FK on the table, and the history query never joins the task.
        $session->task_id = 0;
        $session->repo_slug = $repoSlug;
        $session->harness = 'opencode';
        $session->status = 'completed';
        $session->handoff = $handoff;
        $session->completed_at = Carbon::now();
        $session->saveOrFail();

        return $session;
    }
}
