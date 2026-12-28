<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RetryHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\CloseHarnessPullRequestTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\ContinueHarnessCodingJobTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\DispatchHarnessCodingTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\ReadHarnessPullRequestFeedbackTool;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

/**
 * Serial because it writes app and company settings, which every paratest process shares.
 */
#[Group('serial')]
class CodingJobOnExistingPullRequestTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string PULL_REQUEST = 'https://github.com/acme/api/pull/12';

    private mixed $endpoint = null;
    private mixed $limit = null;
    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();

        [$app, $company, $user] = $this->context();
        $this->endpoint = $app->get(ConfigurationEnum::STATIC_ENDPOINT->value);
        $this->limit = $company->get(ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value);
        $app->del(ConfigurationEnum::STATIC_ENDPOINT->value);
        $company->set(ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value, 50);

        $this->agent = $this->makeAgent($app, $company, $user);
        $this->agent->set(AgentCustomFieldEnum::GIT_TOKEN->value, 'token');
        $this->agent->set(AgentCustomFieldEnum::ALLOWED_REPOS->value, json_encode([
            ['slug' => 'acme/api', 'url' => 'https://github.com/acme/api.git', 'base_branch' => 'development'],
        ]));
    }

    protected function tearDown(): void
    {
        [$app, $company] = $this->context();
        $settings = [
            [$app, ConfigurationEnum::STATIC_ENDPOINT->value, $this->endpoint],
            [$company, ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value, $this->limit],
        ];

        foreach ($settings as [$holder, $key, $value]) {
            $value === null ? $holder->del($key) : $holder->set($key, $value);
        }

        parent::tearDown();
    }

    public function testTheJobStartsOnThePullRequestsOwnBranch(): void
    {
        $this->fakePullRequest();

        $result = $this->dispatch();
        $session = $this->sessionOf($result);

        $this->assertSame(self::PULL_REQUEST, $result['pull_request']);
        $this->assertSame('feat/theirs', $session->branch);
        $this->assertSame(self::PULL_REQUEST, $session->pull_request_url);
        $this->assertSame('acme/api', $session->repo_slug);
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('branchesThatCannotTakeCommits')]
    public function testAPullRequestThatCannotBePushedToStartsNothing(array $changes, string $reason): void
    {
        $this->fakePullRequest($changes);

        $result = $this->dispatch();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString($reason, $result['error']);
        $this->assertFalse(AgentTaskSession::query()->where('agent_id', $this->agent->getId())->exists());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function branchesThatCannotTakeCommits(): array
    {
        return [
            'closed' => [['state' => 'closed'], 'no longer open'],
            'from a fork' => [
                ['head' => ['ref' => 'patch-1', 'repo' => ['full_name' => 'someone/api']]],
                'comes from a fork',
            ],
            'its fork was deleted' => [['head' => ['ref' => 'patch-1', 'repo' => null]], 'comes from a fork'],
            'a release from the base branch' => [
                ['head' => ['ref' => 'development', 'repo' => ['full_name' => 'acme/api']]],
                'is a base or protected branch',
            ],
            'a branch GitHub does not answer for' => [
                ['head' => ['ref' => 'unreadable', 'repo' => ['full_name' => 'acme/api']]],
                'could not be read',
            ],
            'a branch GitHub protects' => [
                ['head' => ['ref' => '1.x', 'repo' => ['full_name' => 'acme/api']]],
                'is protected on GitHub',
            ],
        ];
    }

    public function testALinkThatIsNotAPullRequestIsSentBack(): void
    {
        $result = $this->dispatch('https://github.com/acme/api/issues/12');

        $this->assertSame('invalid_args', $result['outcome']);
    }

    public function testTwoJobsCannotWorkOnOnePullRequest(): void
    {
        $this->fakePullRequest();
        $first = $this->dispatch();
        $second = $this->dispatch();

        $this->assertSame('noop', $second['outcome']);
        $this->assertSame($first['job_id'], $second['job_id']);
    }

    public function testARetryStaysOnThePullRequest(): void
    {
        $this->fakePullRequest();
        $failed = $this->end($this->sessionOf($this->dispatch()));

        $retry = new RetryHarnessSessionAction($failed)->execute();

        $this->assertSame('feat/theirs', $retry->branch);
        $this->assertSame(self::PULL_REQUEST, $retry->pull_request_url);
    }

    public function testTheAgentNeverClosesAPullRequestSomeoneElseOpened(): void
    {
        $this->fakePullRequest();
        $first = $this->dispatch();
        $this->end($this->sessionOf($first));
        $followUp = new ContinueHarnessCodingJobTool($this->agent)($first['job_id'], 'One more fix');
        $this->end($this->sessionOf($followUp));
        $again = $this->dispatch();

        foreach ([$first, $followUp, $again] as $job) {
            $result = new CloseHarnessPullRequestTool($this->agent)($job['job_id'], 'Superseded by #13.');

            $this->assertSame('denied', $result['outcome']);
            $this->assertStringContainsString('Someone else opened', $result['error']);
        }
    }

    public function testItsOwnPullRequestGivenByLinkStaysItsOwn(): void
    {
        $this->fakePullRequest();
        $own = $this->sessionOf(new DispatchHarnessCodingTaskTool($this->agent)('New work', 'acme/api'));
        $own->pull_request_url = self::PULL_REQUEST;
        $this->end($own);

        $this->assertFalse($this->sessionOf($this->dispatch())->isOnAdoptedPullRequest());
    }

    public function testAnApprovedPlanIsBuiltOnThePullRequestItWasWrittenOn(): void
    {
        $this->fakePullRequest();
        $planned = $this->approvedPlan();

        $build = $this->sessionOf(
            new DispatchHarnessCodingTaskTool($this->agent)(task: 'Build it', approved_plan_of: $planned->task_id)
        );

        $this->assertFalse($build->isPlanOnly());
        $this->assertSame('feat/theirs', $build->branch);
        $this->assertSame(self::PULL_REQUEST, $build->pull_request_url);
    }

    public function testAnApprovedPlanIsNotBuiltOnAnotherRepositorysPullRequest(): void
    {
        $this->fakePullRequest();

        $result = new DispatchHarnessCodingTaskTool($this->agent)(
            task: 'Build it',
            approved_plan_of: $this->approvedPlan()->task_id,
            pull_request: 'https://github.com/acme/console/pull/3'
        );

        $this->assertSame('denied', $result['outcome']);
        $this->assertStringContainsString('The approved plan is for acme/api', $result['error']);
    }

    public function testAReviewIsReadFromTheLinkAlone(): void
    {
        $this->fakePullRequest();

        $result = new ReadHarnessPullRequestFeedbackTool($this->agent)(pull_request: self::PULL_REQUEST);

        $this->assertTrue($result['success']);
        $this->assertSame('open', $result['state']);
        $this->assertSame('Rename it.', $result['comments'][0]['body']);
        $this->assertArrayNotHasKey('job_id', $result);
    }

    private function approvedPlan(): AgentTaskSession
    {
        [, , $user] = $this->context();
        $planned = $this->end($this->sessionOf(new DispatchHarnessCodingTaskTool($this->agent)(
            task: 'Plan the review fixes',
            plan_only: true,
            pull_request: self::PULL_REQUEST
        )));
        $planned->task->result = ['worker_summary' => 'Rename the method.'];
        $planned->task->saveOrFail();
        $planned->plan->status = PlanStatusEnum::ACTIVE->value;
        $planned->plan->approved_by_user_id = $user->getId();
        $planned->plan->approved_at = now();
        $planned->plan->saveOrFail();

        return $planned;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function fakePullRequest(array $changes = []): void
    {
        $repo = ['full_name' => 'acme/api'];

        Http::fake([
            'api.github.com/repos/acme/api/pulls/12/comments*' => Http::response([
                ['id' => 1, 'user' => ['login' => 'reviewer'], 'body' => 'Rename it.'],
            ]),
            'api.github.com/repos/acme/api/pulls/12/reviews*' => Http::response([]),
            'api.github.com/repos/acme/api/issues/12/comments*' => Http::response([]),
            'api.github.com/repos/acme/api/commits/*' => Http::response(['state' => 'success', 'check_runs' => []]),
            'api.github.com/repos/acme/api/branches/1.x' => Http::response(['protected' => true]),
            'api.github.com/repos/acme/api/branches/unreadable' => Http::response('', 502),
            'api.github.com/repos/acme/api/branches/*' => Http::response(['protected' => false]),
            'api.github.com/graphql' => Http::response([]),
            'api.github.com/repos/acme/api/pulls/12' => Http::response([
                'html_url' => self::PULL_REQUEST,
                'state' => 'open',
                'head' => ['ref' => 'feat/theirs', 'sha' => 'abc', 'repo' => $repo],
                'base' => ['ref' => 'development', 'repo' => $repo],
                ...$changes,
            ]),
            'github.com/acme/api.git/info/refs*' => Http::response(''),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(string $link = self::PULL_REQUEST): array
    {
        return new DispatchHarnessCodingTaskTool($this->agent)(task: 'Fix the review', pull_request: $link);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function sessionOf(array $result): AgentTaskSession
    {
        $this->assertTrue($result['success'], (string) json_encode($result));

        return AgentTaskSession::query()->forTask($result['job_id'])->latest('id')->firstOrFail();
    }

    private function end(AgentTaskSession $session): AgentTaskSession
    {
        $session->status = HarnessStatusEnum::COMPLETED->value;
        $session->saveOrFail();

        return $session;
    }
}
