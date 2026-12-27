<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Intelligence\Agents\Jobs\RespondToMentionJob;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Enums\TaskProgressEnum;
use Kanvas\NervousSystem\Plan\Jobs\NotifyPlanOwnerOfBlockedPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\NotifyPlanOwnerOfCompletedPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\PostStillWorkingUpdateJob;
use Kanvas\NervousSystem\Plan\Jobs\ReportTaskProgressJob;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Project\Jobs\NotifyProjectOwnerOfBlockedPlanJob;
use Kanvas\Social\Messages\Jobs\ProcessMessageMentionsJob;
use Kanvas\Social\Messages\Models\Message;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * On the shared default queue, a sync of another customer holds an agent's wake for as long as it runs.
 */
class AgentWakesQueueTest extends TestCase
{
    use DatabaseTransactions;
    use MakesPlans;

    private const string QUEUE = 'agent-wakes';

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence'];

    public function testWhatWakesAnAgentOrReportsItsWorkHasItsOwnQueue(): void
    {
        $plan = $this->makePlan();

        $jobs = [
            new WakeAgentForPlanJob($plan, WakeAgentForPlanJob::REASON_COMMENT),
            new NotifyPlanOwnerOfBlockedPlanJob($plan),
            new NotifyPlanOwnerOfCompletedPlanJob($plan),
            new NotifyProjectOwnerOfBlockedPlanJob($plan),
            new ReportTaskProgressJob($this->makeTask($plan), TaskProgressEnum::STARTED, 'Started.'),
            new PostStillWorkingUpdateJob(new Session()),
            new ProcessMessageMentionsJob(new Message()),
            new RespondToMentionJob($plan->agent, new Message()),
        ];

        foreach ($jobs as $job) {
            $this->assertInstanceOf(ShouldQueue::class, $job);
            $this->assertSame(self::QUEUE, $job->queue, $job::class);
        }
    }

    public function testEveryComposeFileRunsAWorkerForIt(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.1.x.yml', 'docker-compose.development.yml'] as $file) {
            $service = Yaml::parseFile(base_path($file), Yaml::PARSE_CUSTOM_TAGS)['services']['agent-wakes-queue'];

            $this->assertStringContainsString('--queue=' . self::QUEUE . ' ', $service['command'][2], $file);
            $this->assertGreaterThan(1, $service['deploy']['replicas'], $file);
        }
    }
}
