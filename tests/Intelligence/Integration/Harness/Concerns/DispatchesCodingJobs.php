<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness\Concerns;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;

/**
 * An agent whose jobs launch on `acme/api`, whose usual base branch is `development`. It writes app and company
 * settings, so a test class using it belongs in the serial group.
 */
trait DispatchesCodingJobs
{
    use CreatesHarnessAgents;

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

    /**
     * The plan run finished and a person approved what it wrote.
     *
     * @param array<string, mixed> $planRun
     */
    private function approve(array $planRun): AgentTaskSession
    {
        [, , $user] = $this->context();
        $planned = $this->end($this->sessionOf($planRun));
        $planned->task->result = ['worker_summary' => 'Rename the method.'];
        $planned->task->saveOrFail();
        $planned->plan->status = PlanStatusEnum::ACTIVE->value;
        $planned->plan->approved_by_user_id = $user->getId();
        $planned->plan->approved_at = now();
        $planned->plan->saveOrFail();

        return $planned;
    }
}
