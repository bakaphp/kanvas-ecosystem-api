<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Approvals\CodingPushApprovalHandler;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Events\AgentChatResponseEvent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\AnswerHarnessCodingPermissionTool;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Override;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\TestCase;

/**
 * Who is asked when a coding job wants to run something, and what their answer covers.
 */
final class CodingPermissionTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string ASKED = 'needs your OK to run';

    #[Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testAHarmlessRequestGoesToTheAgentFirstAndToThePersonOnlyWhenItStaysOpen(): void
    {
        Bus::fake([WakeAgentForPlanJob::class]);
        Notification::fake();
        [$run, $channel] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_PERMISSION);
        $tick = $this->waitingOn(['per_1' => ['git status'], 'per_2' => ['awk 1 .env', 'true']]);
        $start = Carbon::parse('2026-12-14 10:00:00');

        Carbon::setTestNow($start);
        new AbsorbHarnessTickAction($run, $tick)->execute();
        new AbsorbHarnessTickAction($run->refresh(), $tick)->execute();

        Bus::assertDispatchedTimes(WakeAgentForPlanJob::class, 1);
        Bus::assertDispatched(
            WakeAgentForPlanJob::class,
            fn (WakeAgentForPlanJob $job): bool => str_contains((string) $job->userMessage, 'per_1')
                && str_contains((string) $job->userMessage, 'per_2'),
        );
        $this->assertCount(0, $this->saidIn($channel, self::ASKED));

        Carbon::setTestNow($start->copy()->addMinute());
        new AbsorbHarnessTickAction($run->refresh(), $tick)->execute();
        new AbsorbHarnessTickAction($run->refresh(), $tick)->execute();

        $asked = $this->saidIn($channel, self::ASKED);
        $this->assertCount(1, $asked, 'Both requests in one message, said once.');
        $this->assertStringContainsString("git status\nawk 1 .env\n", $asked[0]);
    }

    public function testARiskyRequestIsAskedAtOnceWithButtonsInTheChatAndPlainTextElsewhere(): void
    {
        Bus::fake([WakeAgentForPlanJob::class]);
        Event::fake([AgentChatResponseEvent::class]);
        Notification::fake();
        [$run, $channel] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_PERMISSION);

        new AbsorbHarnessTickAction($run, $this->waitingOn(['per_1' => ['rm -rf vendor']]))->execute();

        Bus::assertNotDispatched(WakeAgentForPlanJob::class);
        $asked = $this->saidIn($channel, self::ASKED);
        $this->assertCount(1, $asked);
        $this->assertStringNotContainsString('kanvas-artifact', $asked[0], 'A channel row or Slack would show the JSON.');
        Event::assertDispatched(
            AgentChatResponseEvent::class,
            function (AgentChatResponseEvent $event) use ($run): bool {
                $sent = json_encode($event->broadcastWith(), JSON_UNESCAPED_SLASHES);

                return str_contains($sent, 'kanvas-artifact')
                    && str_contains($sent, 'Allow once')
                    && str_contains($sent, 'Deny: job ' . $run->task_id . ', permission per_1.');
            },
        );
    }

    public function testAnAnswerSaysExactlyWhatItAllowed(): void
    {
        [$run, $harness] = $this->askedToRun(['per_1' => ['git status', 'true']]);
        $harness->expects($this->once())->method('answerPermission');

        $result = $this->tool($run, $harness)->__invoke($run->task_id, 'per_1', 'once');

        $this->assertTrue($result['success']);
        $this->assertSame(['git status'], $result['commands']);
    }

    public function testAYesForAnEarlierRequestNeverAnswersTheOneThatReplacedIt(): void
    {
        [$run, $harness] = $this->askedToRun(['per_2' => ['git log']]);
        $harness->expects($this->never())->method('answerPermission');

        $result = $this->tool($run, $harness)->__invoke(
            $run->task_id,
            'per_1',
            'once',
            relaying_human_instruction: true
        );

        $this->assertNotTrue($result['success'] ?? false);
        $this->assertSame([['permission_id' => 'per_2', 'commands' => ['git log']]], $result['pending_permissions']);
    }

    public function testTheAgentCannotAllowARiskyCommandItselfButPassesOnThePersonsYes(): void
    {
        [$run, $harness] = $this->askedToRun(['per_1' => ['rm -rf vendor']]);
        $harness->expects($this->once())->method('answerPermission');
        $tool = $this->tool($run, $harness);

        $alone = $tool->__invoke($run->task_id, 'per_1', 'once');
        $relayed = $tool->__invoke(
            $run->task_id,
            'per_1',
            'once',
            relaying_human_instruction: true
        );

        $this->assertSame('denied', $alone['outcome']);
        $this->assertStringContainsString('rm -rf vendor', $alone['error']);
        $this->assertTrue($relayed['success']);
    }

    public function testAnApprovedPushIsOfTheRunTheApproverWasShown(): void
    {
        [$run] = $this->codingJobInAConversation(HarnessStatusEnum::FAILED);
        $later = $run->replicate(['uuid']);
        $later->saveOrFail();
        $request = new ApprovalRequest();
        $request->entity_id = $run->task_id;
        $request->payload = ['session_uuid' => $run->uuid, 'work_in_progress' => 'waiting on a question'];

        $handler = new CodingPushApprovalHandler();
        $session = new ReflectionMethod($handler, 'sessionFor')->invoke($handler, $request);

        $this->assertSame($run->getId(), $session->getId());
    }

    /**
     * @param array<string, list<string>> $requests
     * @return array{0: AgentTaskSession, 1: AgentHarness&MockObject}
     */
    private function askedToRun(array $requests): array
    {
        [$run] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_PERMISSION);
        $harness = $this->createMock(AgentHarness::class);
        $harness->method('poll')->willReturn($this->waitingOn($requests));

        return [$run, $harness];
    }

    private function tool(AgentTaskSession $run, AgentHarness $harness): AnswerHarnessCodingPermissionTool
    {
        return new AnswerHarnessCodingPermissionTool($run->agent, harness: $harness);
    }

    /**
     * @param array<string, list<string>> $requests commands per permission id
     */
    private function waitingOn(array $requests): HarnessTick
    {
        return new HarnessTick(
            status: HarnessStatusEnum::AWAITING_PERMISSION,
            usage: new HarnessUsage(),
            permissions: array_map(
                fn (string $id): HarnessPermissionRequest => new HarnessPermissionRequest($id, 'shell', $requests[$id]),
                array_keys($requests)
            ),
        );
    }
}
