<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RecoverSilentHarnessRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\LaunchStageEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionPostMortemService;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningStep;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Events\AgentChatResponseEvent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\NativeChannelDeliveryService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Enums\PlanBlockedNeedsEnum;
use Kanvas\NervousSystem\Plan\Enums\PlanChangeTypeEnum;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskProgressEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Events\PlanBroadcast;
use Kanvas\NervousSystem\Plan\Jobs\NotifyPlanOwnerOfBlockedPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\NotifyPlanOwnerOfCompletedPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\PostStillWorkingUpdateJob;
use Kanvas\NervousSystem\Plan\Jobs\ReportTaskProgressJob;
use Kanvas\NervousSystem\Plan\Listeners\WakeProjectManagerOnPlanOutcomeListener;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Services\BlockOutcomeDeliveryService;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\NotifyProjectOwnerOfBlockedPlanJob;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;
use Tests\TestCase;
use Tests\Traits\MakesPlans;
use Tests\Traits\SwitchesAppSetting;

/**
 * Reporting back where the work was asked for.
 *
 * Plan 26824 finished, the alert landed in the right DM, and the person watching that DM saw nothing —
 * they only knew because the email arrived. A chat thread renders by SESSION (`session_id`, the
 * `ai-chat` type), and the alert had neither, so it sat on the channel outside the conversation. It was
 * also authored by the WORKER, which in a DM with the PM is a stranger interrupting.
 */
final class PlanReportsBackToTheConversationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesPlans;
    use SwitchesAppSetting;

    protected $connectionsToTransact = ['mysql', 'intelligence', 'social'];

    public function testTheDoneReportLandsInTheConversationAsATurnFromThePm(): void
    {
        Notification::fake();

        [$plan, $pm, $session] = $this->plannedInAConversation();

        // Quietly: the observer would dispatch the very job this test runs by hand.
        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();

        new NotifyPlanOwnerOfCompletedPlanJob($plan->fresh())->handle();

        $posted = $this->lastMessageOn($session->channel_id);

        $this->assertNotNull($posted, 'Nothing reached the conversation at all.');
        $this->assertSame(
            $session->uuid,
            $posted->message['session_id'] ?? null,
            'Without the session the chat renders nothing — this is the 26824 symptom.'
        );
        $this->assertSame(
            $pm->user->getId(),
            (int) $posted->users_id,
            'The person is talking to the PM; the worker posting in that DM is a stranger.'
        );
    }

    /**
     * Writing the row is not delivery.
     *
     * The chat renders live off `AgentChatResponseEvent` on the agent's Pusher channel, and
     * `PostChannelMessageAction` broadcasts nothing — so the report was in the thread and simply never
     * appeared, which is indistinguishable from never having been sent.
     */
    public function testTheDoneReportIsPushedIntoTheLiveChat(): void
    {
        Notification::fake();
        Event::fake([AgentChatResponseEvent::class]);

        [$plan, $pm, $session] = $this->plannedInAConversation();

        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();

        new NotifyPlanOwnerOfCompletedPlanJob($plan->fresh())->handle();

        Event::assertDispatched(
            AgentChatResponseEvent::class,
            fn (AgentChatResponseEvent $event): bool => $event->agent()->getId() === $pm->getId(),
        );
    }

    /**
     * The chat renders the TRANSCRIPT, not the channel.
     *
     * `agent_conversation_messages` is what the control-center chat reads (`?session=` in its URL is
     * the `agent_conversations` row). A report written only to Social `messages` is in the right room
     * and the wrong record — delivered, and indistinguishable from never sent.
     */
    public function testTheDoneReportIsAppendedToTheChatTranscript(): void
    {
        Notification::fake();

        [$plan, $pm, $session] = $this->plannedInAConversation();

        $conversationId = (string) Str::uuid7();
        DB::connection('intelligence')->table('agent_conversations')->insert([
            'id' => $conversationId,
            'user_id' => $this->human()->getId(),
            'agent_id' => $pm->getId(),
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->human()->getCurrentCompany()->getId(),
            // ConversationMessageStore keys the conversation by putting the SESSION id in `title`.
            'title' => $session->uuid,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();

        new NotifyPlanOwnerOfCompletedPlanJob($plan->fresh())->handle();

        $turn = DB::connection('intelligence')
            ->table('agent_conversation_messages')
            ->where('conversation_id', $conversationId)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($turn, 'The chat reads this table — nothing here means nothing rendered.');
        $this->assertSame('assistant', $turn->role);
        $this->assertStringContainsString((string) $plan->title, (string) $turn->content);
    }

    /**
     * One session id can own several conversations, and only one of them is the thread being read.
     *
     * Plan 27699 reported into a 13-message stray while the person watched the 1148-message thread —
     * four rows shared `ai-assist-15776-Users-2-2-11479`, and picking the newest by id chose wrong.
     * The row has to be resolved the way `ConversationMessageStore` resolves it, or the report is filed
     * beside the conversation instead of in it.
     */
    public function testTheReportGoesToTheSameConversationTheAgentsOwnTurnsUse(): void
    {
        Notification::fake();

        [$plan, $pm, $session] = $this->plannedInAConversation();

        $theOneBeingRead = $this->conversationFor($pm, $session->uuid);
        // A later duplicate on the same session — newest by id, and the wrong answer.
        $stray = $this->conversationFor($pm, $session->uuid);

        $this->assertGreaterThan($theOneBeingRead, $stray, 'Precondition: the stray sorts newer.');

        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();

        new NotifyPlanOwnerOfCompletedPlanJob($plan->fresh())->handle();

        $this->assertSame(
            1,
            DB::connection('intelligence')->table('agent_conversation_messages')
                ->where('conversation_id', $theOneBeingRead)->count(),
        );
        $this->assertSame(
            0,
            DB::connection('intelligence')->table('agent_conversation_messages')
                ->where('conversation_id', $stray)->count(),
            'Filed beside the conversation instead of in it.',
        );
    }

    /** A thread nobody has open is not somewhere to file a report — no conversation is invented. */
    public function testNoTranscriptTurnIsWrittenWhenThereIsNoConversation(): void
    {
        Notification::fake();

        [$plan, , $session] = $this->plannedInAConversation();

        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();

        new NotifyPlanOwnerOfCompletedPlanJob($plan->fresh())->handle();

        $this->assertSame(
            0,
            DB::connection('intelligence')->table('agent_conversations')->where('title', $session->uuid)->count(),
        );
    }

    /**
     * A web conversation has no connector behind it, so the push is a no-op and must stay silent —
     * this is the path every in-app plan takes, and it runs on every completion.
     */
    public function testAWebConversationPushesNothingOutward(): void
    {
        [, , $session] = $this->plannedInAConversation();

        /** @var Channel $channel */
        $channel = Channel::query()->where('id', $session->channel_id)->firstOrFail();

        $this->assertFalse(
            NativeChannelDeliveryService::deliver($channel, 'done', null, null),
            'A plain channel has no connector to push over.',
        );
    }

    /**
     * The Slack destination comes from the session `canal_id`, not the channel slug: the slug is
     * lowercased and Slack ids are case-sensitive, so a slug-derived target posts to the wrong place
     * or nowhere. Thread ts is what keeps the report under the original message.
     */
    public function testTheSlackTargetIsParsedFromTheSessionCanalId(): void
    {
        $parse = new ReflectionMethod(NativeChannelDeliveryService::class, 'slackTargetFromCanalId');

        $this->assertSame(
            ['C09ABCDEF', '1712345678.9012'],
            $parse->invoke(null, 'slack:T01TEAM:C09ABCDEF:1712345678.9012'),
        );
        $this->assertSame(['C09ABCDEF', ''], $parse->invoke(null, 'slack:T01TEAM:C09ABCDEF'));
        $this->assertSame(['', ''], $parse->invoke(null, null), 'No canal_id means no Slack target.');
        $this->assertSame(
            ['', ''],
            $parse->invoke(null, '5551234567@s.whatsapp.net'),
            'A WhatsApp canal_id must not resolve as a Slack channel.',
        );
    }

    /** A block only a person can clear reaches them, even when the plan sits under a project. */
    public function testAHumanBlockOnAProjectPlanReachesTheConversation(): void
    {
        Bus::fake();

        [$plan] = $this->plannedInAConversation();

        $plan->blocked_needs = PlanBlockedNeedsEnum::HUMAN->value;
        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->save();

        Bus::assertDispatched(NotifyPlanOwnerOfBlockedPlanJob::class);
        Bus::assertNotDispatched(NotifyProjectOwnerOfBlockedPlanJob::class);
    }

    /**
     * The person asked for it in this conversation and is waiting there, so a block reaches them whatever
     * it needs: left on the board, a missing capability was never heard by the one person who could act.
     */
    public function testACapabilityBlockOnAPlanAskedInAConversationReachesIt(): void
    {
        Bus::fake();

        [$plan] = $this->plannedInAConversation();

        $plan->blocked_needs = PlanBlockedNeedsEnum::CAPABILITY->value;
        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->save();

        Bus::assertDispatched(
            NotifyPlanOwnerOfBlockedPlanJob::class,
            fn (NotifyPlanOwnerOfBlockedPlanJob $job): bool => $job->blockOutcomeId !== null
        );
        Bus::assertNotDispatched(NotifyProjectOwnerOfBlockedPlanJob::class);
    }

    /**
     * A missing tool on a plan nobody asked for in a conversation is an operator's problem: it stays with
     * the project digest.
     */
    public function testACapabilityBlockOnABoardPlanStaysWithTheProjectDigest(): void
    {
        Bus::fake();

        $plan = $this->plannedOnTheBoard();

        $plan->blocked_needs = PlanBlockedNeedsEnum::CAPABILITY->value;
        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->save();

        Bus::assertDispatched(NotifyProjectOwnerOfBlockedPlanJob::class);
        Bus::assertNotDispatched(NotifyPlanOwnerOfBlockedPlanJob::class);
    }

    /** Unclassified blocks on a board plan keep the old behaviour rather than newly interrupting anyone. */
    public function testAnUnclassifiedBlockOnABoardPlanKeepsTheProjectDigest(): void
    {
        Bus::fake();

        $plan = $this->plannedOnTheBoard();

        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->save();

        Bus::assertDispatched(NotifyProjectOwnerOfBlockedPlanJob::class);
        Bus::assertNotDispatched(NotifyPlanOwnerOfBlockedPlanJob::class);
    }

    /**
     * Blocked on the PM's own board: its answer is for the person who asked, who is in the conversation
     * and not on the board, and the blocked alert stands down for it instead of saying it again.
     */
    public function testThePmsAnswerToABlockedPlanOnItsOwnBoardLandsInTheConversationOnce(): void
    {
        Notification::fake();
        Bus::fake([
            NotifyPlanOwnerOfBlockedPlanJob::class,
            NotifyProjectOwnerOfBlockedPlanJob::class,
            WakeAgentForProjectJob::class,
        ]);

        [$plan, $pm, $session] = $this->plannedInAConversation();
        $pm->type->update(['handler' => SalesNeuronAgentStub::class]);

        $plan->blocked_needs = PlanBlockedNeedsEnum::CAPABILITY->value;
        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->save();

        new WakeProjectManagerOnPlanOutcomeListener()->handle(new PlanBroadcast(
            $plan->refresh(),
            PlanChangeTypeEnum::UPDATED,
            previousStatus: PlanStatusEnum::ACTIVE->value,
        ));

        $cycle = new BlockOutcomeDeliveryService($plan)->currentCycleId();
        $this->assertNotNull($cycle);
        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->blockOutcomeId === $cycle
        );

        new WakeAgentForProjectJob(
            $plan->project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'Plan ' . $plan->getId() . ' is now blocked.',
            wakeAgent: $pm->refresh(),
            aboutPlan: $plan->fresh(),
            blockOutcomeId: $cycle,
        )->handle();

        $posted = $this->lastMessageOn($session->channel_id);

        $this->assertNotNull($posted, 'The person who asked never heard the plan was blocked.');
        $this->assertSame($session->uuid, $posted->message['session_id'] ?? null);
        $this->assertSame($pm->user->getId(), (int) $posted->users_id);

        new NotifyPlanOwnerOfBlockedPlanJob($plan->fresh(), $cycle)->handle();

        $this->assertSame($posted->getId(), $this->lastMessageOn($session->channel_id)?->getId());
    }

    private function plannedOnTheBoard(): Plan
    {
        [$plan] = $this->plannedInAConversation();
        $plan->origin_channel_id = null;
        $plan->origin_session_id = null;
        $plan->origin_users_id = null;
        $plan->saveQuietly();

        return $plan->fresh();
    }

    /**
     * @return array{0: Plan, 1: Agent, 2: Session}
     */
    private function plannedInAConversation(): array
    {
        $app = app(Apps::class);
        $company = $this->human()->getCurrentCompany();

        $pm = $this->makeAgent();
        $project = new CreateProjectAction(ProjectData::from(
            $app,
            $this->human(),
            $company,
            ['title' => 'Reporting ' . fake()->unique()->lexify('?????'), 'agent_id' => $pm->getId()],
        ))->execute();

        $channel = new CreateChannelAction(
            new ChannelDto(
                apps: $app,
                companies: $company,
                users: $this->human(),
                entity_id: (int) $this->human()->getKey(),
                entity_namespace: Users::class,
                name: 'DM ' . fake()->unique()->lexify('?????'),
                slug: (string) Str::uuid(),
            ),
        )->execute();

        $session = Session::create([
            'uuid' => 'ai-assist-' . fake()->unique()->lexify('?????'),
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'entity_namespace' => Users::class,
            'entity_id' => $this->human()->getId(),
            'agents_id' => $pm->getId(),
            'channel_id' => $channel->getId(),
            'content' => '',
            'user' => ['id' => $this->human()->getId()],
        ]);

        $plan = $this->makePlan([
            'project_id' => $project->getId(),
            'created_by_agent_id' => $pm->getId(),
            'origin_channel_id' => $channel->getId(),
            'origin_session_id' => $session->getId(),
            'origin_users_id' => $this->human()->getId(),
            'status' => PlanStatusEnum::ACTIVE->value,
            'completion_pct' => 100,
        ], $this->makeAgent());

        return [$plan->fresh(), $pm, $session];
    }

    /**
     * The worker finished every task and left the plan open: the PM is woken, and what it answers is
     * for the person who asked — who is in this conversation, not on the project channel.
     */
    public function testThePmsAnswerToAFinishedPlanLandsInTheConversation(): void
    {
        Notification::fake();

        [$plan, $pm, $session] = $this->plannedInAConversation();
        $pm->type->update(['handler' => SalesNeuronAgentStub::class]);

        new WakeAgentForProjectJob(
            $plan->project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'Every task on plan ' . $plan->getId() . ' is finished.',
            wakeAgent: $pm->refresh(),
            reportsOn: $plan,
        )->handle();

        $posted = $this->lastMessageOn($session->channel_id);

        $this->assertNotNull($posted, 'The person who asked never heard the work was done.');
        $this->assertSame($session->uuid, $posted->message['session_id'] ?? null);
        $this->assertSame($pm->user->getId(), (int) $posted->users_id);
    }

    /** The PM already answered in that conversation; the generic "Done" would only repeat it. */
    public function testTheDoneAlertSkipsAConversationThePmAlreadyAnswered(): void
    {
        Notification::fake();

        [$plan, , $session] = $this->plannedInAConversation();
        $plan->rememberAnswerIsComing();

        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();

        new NotifyPlanOwnerOfCompletedPlanJob($plan->fresh())->handle();

        $this->assertNull($this->lastMessageOn($session->channel_id));
    }

    public function testASilentChatHearsTheWorkIsStillRunning(): void
    {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        $this->runningTask($plan, startedMinutesAgo: 6);
        $this->saidInTheChat($this->conversationFor($pm, $session->uuid), minutesAgo: 4);
        // The queue runs it with nobody signed in, so the scopes may not fall back to a current user.
        Auth::forgetGuards();

        new PostStillWorkingUpdateJob($session)->handle();

        $posted = $this->lastMessageOn($session->channel_id);

        $this->assertNotNull($posted, 'Three silent minutes and the chat heard nothing.');
        $this->assertStringContainsString('Still working on it', (string) $posted->message['content']);
        $this->assertStringContainsString('6 min so far', (string) $posted->message['content']);
        $this->assertSame($session->uuid, $posted->message['session_id'] ?? null);
        $this->assertSame($pm->user->getId(), (int) $posted->users_id);
    }

    /**
     * The agent that handed the task over is the one the person talks to, so the line is its turn in that
     * conversation, and its next turn reads it from the transcript.
     */
    public function testATaskProgressLineIsATurnFromThePmInTheConversation(): void
    {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        $task = $this->runningTask($plan, startedMinutesAgo: 1);
        Auth::forgetGuards();

        new ReportTaskProgressJob(
            $task,
            TaskProgressEnum::LAUNCHED,
            '🚀 "Ticket 3 design" is running on the factory Mac.',
        )->handle();

        $posted = $this->lastMessageOn($session->channel_id);

        $this->assertNotNull($posted, 'the person never heard the run started');
        $this->assertStringContainsString('is running on the factory Mac', (string) $posted->message['content']);
        $this->assertSame($session->uuid, $posted->message['session_id'] ?? null);
        $this->assertSame($pm->user->getId(), (int) $posted->users_id);
    }

    #[Group('serial')]
    public function testOnlyATaskAnotherAgentHandedOverFromAConversationIsReported(): void
    {
        [$plan, $pm] = $this->plannedInAConversation();
        $handedOver = $this->runningTask($plan, startedMinutesAgo: 1);
        $sub = $this->runningTask($plan, startedMinutesAgo: 1);
        $sub->parent_task_id = $handedOver->getId();
        $sub->saveOrFail();
        $pmHolds = $this->runningTask($plan, startedMinutesAgo: 1);
        $pmHolds->agent_id = $pm->getId();
        $pmHolds->saveOrFail();
        $question = $this->runningTask($plan, startedMinutesAgo: 1);
        $question->parent_task_id = $pmHolds->getId();
        $question->agent_id = $plan->agent_id;
        $question->saveOrFail();
        $ownPlan = $this->makePlan(
            ['created_by_agent_id' => $pm->getId(), 'origin_session_id' => $plan->origin_session_id],
            $pm,
        );
        $ownTask = $this->runningTask($ownPlan, startedMinutesAgo: 1);
        $noConversation = $this->runningTask(
            $this->makePlan(['created_by_agent_id' => $pm->getId()]),
            startedMinutesAgo: 1,
        );

        $this->withAppSetting(AgentRunConfigurationEnum::TASK_PROGRESS_UPDATES->value, true, function () use (
            $handedOver,
            $sub,
            $question,
            $ownTask,
            $noConversation
        ): void {
            $this->assertTrue(ReportTaskProgressJob::isReported($handedOver));
            $this->assertFalse(ReportTaskProgressJob::isReported($sub), 'a run is said through the task it works');
            $this->assertTrue(ReportTaskProgressJob::isReported($question), 'another agent answers the PM');
            $this->assertFalse(ReportTaskProgressJob::isReported($ownTask), 'its own work is not news to it');
            $this->assertFalse(ReportTaskProgressJob::isReported($noConversation), 'nowhere to say it');
        });

        $this->withAppSetting(
            AgentRunConfigurationEnum::TASK_PROGRESS_UPDATES->value,
            false,
            fn () => $this->assertFalse(ReportTaskProgressJob::isReported($handedOver), 'the app has not turned it on')
        );
    }

    public function testAChatThatSpokeInTheLastThreeMinutesHearsNothing(): void
    {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        $this->runningTask($plan, startedMinutesAgo: 6);
        $this->saidInTheChat($this->conversationFor($pm, $session->uuid), minutesAgo: 1);

        new PostStillWorkingUpdateJob($session)->handle();

        $this->assertNull($this->lastMessageOn($session->channel_id));
    }

    /** Waiting on a person is not "still working": nothing is running. */
    public function testAPlanWithNothingRunningSendsNoUpdate(): void
    {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        $this->makeTask($plan);
        $this->saidInTheChat($this->conversationFor($pm, $session->uuid), minutesAgo: 10);

        new PostStillWorkingUpdateJob($session)->handle();

        $this->assertNull($this->lastMessageOn($session->channel_id));
    }

    #[Group('serial')]
    public function testTheSweepQueuesOneUpdatePerChatWithWorkRunning(): void
    {
        Bus::fake();

        [$plan, , $session] = $this->plannedInAConversation();
        $this->runningTask($plan, startedMinutesAgo: 6);

        $this->sweep();

        Bus::assertDispatched(
            PostStillWorkingUpdateJob::class,
            fn (PostStillWorkingUpdateJob $job): bool => $job->session->getId() === $session->getId()
        );
    }

    #[Group('serial')]
    public function testTheSweepSkipsAnAppThatHasNotTurnedTheUpdatesOn(): void
    {
        Bus::fake();

        [$plan, , $session] = $this->plannedInAConversation();
        $this->runningTask($plan, startedMinutesAgo: 6);

        $this->sweep(enabled: false);

        Bus::assertNotDispatched(
            PostStillWorkingUpdateJob::class,
            fn (PostStillWorkingUpdateJob $job): bool => $job->session->getId() === $session->getId()
        );
    }

    /** A factory run is created in progress and never stamps started_at; it is still running. */
    #[Group('serial')]
    public function testAFactoryRunWithNoStartTimeStillCounts(): void
    {
        Bus::fake();

        [$plan, , $session] = $this->plannedInAConversation();
        $run = $this->makeTask($plan, TaskStatusEnum::IN_PROGRESS);
        $run->agent_id = $plan->agent_id;
        $run->saveOrFail();

        $this->sweep();

        Bus::assertDispatched(
            PostStillWorkingUpdateJob::class,
            fn (PostStillWorkingUpdateJob $job): bool => $job->session->getId() === $session->getId()
        );
    }

    /**
     * The real shape of factory work: the step on the person's plan waits, and its run is a sub-task on a
     * plan of its own. The update names the step and times the run.
     */
    public function testAStepWaitingOnItsFactoryRunIsStillWorking(): void
    {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        $this->factoryStepWithItsRun($plan);

        $this->saidInTheChat($this->conversationFor($pm, $session->uuid), minutesAgo: 4);

        new PostStillWorkingUpdateJob($session)->handle();

        $content = (string) $this->lastMessageOn($session->channel_id)?->message['content'];
        $this->assertStringContainsString('"Audit the template"', $content);
        $this->assertStringContainsString('7 min so far', $content);
    }

    public function testAStepWhoseRunWaitsOnAPermissionSaysItIsWaiting(): void
    {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        [, $run] = $this->factoryStepWithItsRun($plan);
        $this->runSession($run, HarnessStatusEnum::AWAITING_PERMISSION);
        $this->saidInTheChat($this->conversationFor($pm, $session->uuid), minutesAgo: 4);

        new PostStillWorkingUpdateJob($session)->handle();

        $content = (string) $this->lastMessageOn($session->channel_id)?->message['content'];
        $this->assertStringContainsString('is waiting for your answer on "Audit the template"', $content);
        $this->assertStringNotContainsString('min so far', $content);
    }

    /**
     * The Mac answers every poll while a step hangs, so the task row still says in progress: the update
     * reads the run's own last step instead, and says it is not moving.
     */
    public function testARunWithNoNewStepIsNotCalledStillWorking(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(HarnessStatusEnum::RUNNING, [
            'endpoint' => 'http://127.0.0.1:4097',
            'last_message_at' => now()->subMinutes(5)->getTimestampMs(),
        ]);

        $this->assertStringContainsString('Not moving right now', $content);
        $this->assertStringNotContainsString('Still working', $content);
        $this->assertStringContainsString('has made no new step for 5 min on "Audit the template"', $content);
        $this->assertStringContainsString(
            'the step is stopped at ' . SessionPostMortemService::WEDGED_AFTER_MINUTES . ' min',
            $content
        );
    }

    /** A native build is one ten-minute step: the chat was told "Not moving" while iOS compiled. */
    public function testACommandStillRunningIsWorkNotStuck(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(
            HarnessStatusEnum::RUNNING,
            [
                'endpoint' => 'http://127.0.0.1:4097',
                'last_message_at' => now()->subMinutes(5)->getTimestampMs(),
            ],
            running: $this->tickRunning('shell', minutesAgo: 4, activity: 'running `.kanvas/device app --env prod`'),
        );

        $this->assertStringContainsString('Still working on it', $content);
        $this->assertStringNotContainsString('Not moving', $content);
        $this->assertStringContainsString(
            'running `.kanvas/device app --env prod` for 4 min on "Audit the template"',
            $content
        );
    }

    /** A command the agent ran again starts its clock over: "for 0 min" read like a stall. */
    public function testACommandStartedThisMinuteSaysJustStarted(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(
            HarnessStatusEnum::RUNNING,
            [
                'endpoint' => 'http://127.0.0.1:4097',
                'last_message_at' => now()->subMinutes(5)->getTimestampMs(),
            ],
            running: $this->tickRunning('shell', minutesAgo: 0, activity: 'running `.kanvas/device app --env prod`'),
        );

        $this->assertStringContainsString('running `.kanvas/device app --env prod` just started', $content);
        $this->assertStringNotContainsString('for 0 min', $content);
    }

    public function testAnExecuteCallPastItsLimitIsStillCalledStuck(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(
            HarnessStatusEnum::RUNNING,
            [
                'endpoint' => 'http://127.0.0.1:4097',
                'last_message_at' => now()->subMinutes(5)->getTimestampMs(),
            ],
            running: $this->tickRunning(
                RecoverSilentHarnessRunAction::EXECUTE_TOOL,
                minutesAgo: RecoverSilentHarnessRunAction::HUNG_EXECUTE_MINUTES + 1,
                activity: 'running code',
            ),
        );

        $this->assertStringContainsString('Not moving right now', $content);
    }

    public function testTheRunningCommandIsForgottenOnceItReturns(): void
    {
        [$plan] = $this->plannedInAConversation();
        [, $run] = $this->factoryStepWithItsRun($plan);
        $runSession = $this->runSession($run, HarnessStatusEnum::RUNNING, ['endpoint' => 'http://127.0.0.1:4097']);

        RunningStep::record($runSession, $this->tickRunning('shell', minutesAgo: 2, activity: 'running `yarn test`'));
        $this->assertSame('running `yarn test`', RunningStep::of($runSession)?->activity);

        RunningStep::record($runSession, new HarnessTick(HarnessStatusEnum::RUNNING, new HarnessUsage()));
        $this->assertNull(RunningStep::of($runSession));
    }

    /**
     * The last step time moves only on the next poll, a minute after the nudge: the chat was told "Not
     * moving" while the agent was already working again (run 10685).
     */
    public function testARunJustToldToCarryOnIsNotCalledStuck(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(
            HarnessStatusEnum::RUNNING,
            [
                'endpoint' => 'http://127.0.0.1:4097',
                'last_message_at' => now()->subMinutes(5)->getTimestampMs(),
            ],
            nudgedMinutesAgo: 1
        );

        $this->assertStringContainsString('Still working on it', $content);
        $this->assertStringNotContainsString('Not moving', $content);
        $this->assertStringContainsString('was stuck for 5 min on "Audit the template"', $content);
        $this->assertStringContainsString('its hung step was stopped', $content);
        $this->assertStringContainsString(
            'within ' . RecoverSilentHarnessRunAction::ANSWER_AFTER_NUDGE_MINUTES . ' min',
            $content
        );
    }

    public function testARunStillSilentLongAfterTheNudgeIsCalledStuck(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(
            HarnessStatusEnum::RUNNING,
            [
                'endpoint' => 'http://127.0.0.1:4097',
                'last_message_at' => now()->subMinutes(14)->getTimestampMs(),
            ],
            nudgedMinutesAgo: 4
        );

        $this->assertStringContainsString('Not moving right now', $content);
        $this->assertStringContainsString('has made no new step for 14 min', $content);
        $this->assertStringContainsString('its hung step was stopped', $content);
    }

    public function testARunThatJustMadeAStepIsStillWorking(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(HarnessStatusEnum::RUNNING, [
            'endpoint' => 'http://127.0.0.1:4097',
            'last_message_at' => now()->subMinute()->getTimestampMs(),
        ]);

        $this->assertStringContainsString('Still working on it', $content);
        $this->assertStringContainsString('is on "Audit the template" · 7 min so far', $content);
    }

    /** A run that has not reached the Mac is queued, not working. */
    public function testARunWaitingForTheMacSaysItIsQueued(): void
    {
        $content = $this->stillWorkingUpdateWhileTheRunIs(HarnessStatusEnum::STARTING, [
            'launch_stage' => LaunchStageEnum::WAITING_FOR_FACTORY->value,
        ]);

        $this->assertStringContainsString(
            'is waiting for its turn on the factory Mac on "Audit the template"',
            $content
        );
    }

    /**
     * A factory run is a chat nobody types into, and its plan's asker is the orchestrator's bot user: a
     * permission it asked for reached no one and the run sat until the time limit.
     */
    public function testAFactoryRunsPermissionIsAskedWhereTheWorkWasRequested(): void
    {
        [$plan, , $session] = $this->plannedInAConversation();
        [, $run] = $this->factoryStepWithItsRun($plan);
        $runSession = $this->runSession($run, HarnessStatusEnum::AWAITING_PERMISSION);

        $poster = new class () {
            use PostsSessionActivity;

            public function ask(AgentTaskSession $session, HarnessPermissionRequest $permission): void
            {
                $this->postPermissionRequest($session, $permission);
            }
        };
        $poster->ask($runSession, new HarnessPermissionRequest('per_1', 'webfetch', ['https://example.com/a.php']));

        $content = (string) $this->lastMessageOn($session->channel_id)?->message['content'];
        $this->assertStringContainsString('webfetch: https://example.com/a.php', $content);
        $this->assertStringContainsString('Job ' . $run->getId(), $content);
        $this->assertStringContainsString('per_1', $content);
        $this->assertStringContainsString((string) $runSession->agent?->name, $content);
    }

    /**
     * Answered once, the agent asked again before any poll saw it running: the session never left the
     * waiting state and the second ask was never said. Each ask is said once, by its id.
     */
    public function testEveryNewAskIsSaidOnceEvenWithoutLeavingTheWaitingState(): void
    {
        [$plan, , $session] = $this->plannedInAConversation();
        [, $run] = $this->factoryStepWithItsRun($plan);
        $runSession = $this->runSession($run, HarnessStatusEnum::AWAITING_PERMISSION);

        $tick = fn (string $id): HarnessTick => new HarnessTick(
            status: HarnessStatusEnum::AWAITING_PERMISSION,
            usage: new HarnessUsage(),
            permissions: [new HarnessPermissionRequest($id, 'webfetch', ['https://example.com/' . $id])],
        );

        new AbsorbHarnessTickAction($runSession, $tick('per_first'))->execute();
        new AbsorbHarnessTickAction($runSession->refresh(), $tick('per_first'))->execute();
        new AbsorbHarnessTickAction($runSession->refresh(), $tick('per_second'))->execute();

        $asks = Channel::query()->findOrFail($session->channel_id)->messages()
            ->orderBy('messages.id')
            ->get()
            ->map(fn (Message $message): string => (string) ($message->message['content'] ?? ''))
            ->filter(fn (string $content): bool => str_contains($content, 'webfetch: https://example.com/per_'))
            ->values();

        $this->assertCount(2, $asks, 'Each ask once: the repeat of the first is silent, the second is said.');
        $this->assertStringContainsString('per_first', (string) $asks->first());
        $this->assertStringContainsString('per_second', (string) $asks->last());
    }

    /** A coding chat is the agent's own plan, and that chat reports its own progress minute by minute. */
    #[Group('serial')]
    public function testAnAgentWorkingItsOwnPlanIsNotSwept(): void
    {
        Bus::fake();

        [$plan, , $session] = $this->plannedInAConversation();
        $plan->agent_id = $plan->created_by_agent_id;
        $plan->saveQuietly();
        $this->runningTask($plan, startedMinutesAgo: 6);

        $this->sweep();

        Bus::assertNotDispatched(
            PostStillWorkingUpdateJob::class,
            fn (PostStillWorkingUpdateJob $job): bool => $job->session->getId() === $session->getId()
        );
    }

    #[Group('serial')]
    public function testAStepRunningForHoursIsStuckNotStillWorking(): void
    {
        Bus::fake();

        [$plan, , $session] = $this->plannedInAConversation();
        $this->runningTask($plan, startedMinutesAgo: 240);

        $this->sweep();

        Bus::assertNotDispatched(
            PostStillWorkingUpdateJob::class,
            fn (PostStillWorkingUpdateJob $job): bool => $job->session->getId() === $session->getId()
        );
    }

    /**
     * The switch is an app setting, written to Redis and the ecosystem database: no transaction here rolls
     * it back, so it is put back by hand and every test that runs the sweep is in the serial group.
     */
    private function sweep(bool $enabled = true): void
    {
        $app = app(Apps::class);
        $key = AgentRunConfigurationEnum::STILL_WORKING_UPDATES->value;
        $before = $app->get($key);
        $enabled ? $app->set($key, 1) : $app->del($key);

        try {
            $this->artisan('kanvas:nervous-system:post-still-working-updates')->assertSuccessful()->run();
        } finally {
            $before === null ? $app->del($key) : $app->set($key, $before);
        }
    }

    /** A conversation keyed the way ConversationMessageStore keys one: the session id lives in `title`. */
    private function conversationFor(Agent $agent, string $sessionId): string
    {
        $id = (string) Str::uuid7();

        DB::connection('intelligence')->table('agent_conversations')->insert([
            'id' => $id,
            'user_id' => $this->human()->getId(),
            'agent_id' => $agent->getId(),
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'title' => $sessionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * @return array{0: Task, 1: Task}
     */
    private function factoryStepWithItsRun(Plan $plan): array
    {
        $step = $this->makeTask($plan, TaskStatusEnum::WAITING);
        $step->agent_id = $plan->agent_id;
        $step->title = 'Audit the template';
        $step->saveOrFail();

        $run = $this->makeTask($this->makePlan(['title' => 'Factory run'], $plan->agent), TaskStatusEnum::IN_PROGRESS);
        $run->parent_task_id = $step->getId();
        $run->agent_id = $plan->agent_id;
        $run->created_at = now()->subMinutes(7);
        $run->saveOrFail();

        return [$step, $run];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function runSession(Task $run, HarnessStatusEnum $status, array $attributes = []): AgentTaskSession
    {
        $session = new AgentTaskSession();
        $session->apps_id = $run->apps_id;
        $session->companies_id = $run->companies_id;
        $session->users_id = $this->human()->getId();
        $session->agent_id = $run->agent_id;
        $session->plan_id = $run->plan_id;
        $session->task_id = $run->getId();
        $session->chat_session_id = random_int(900000, 999999);
        $session->harness = HarnessEnum::OPENCODE->value;
        $session->status = $status->value;
        $session->forceFill($attributes);
        $session->saveOrFail();

        return $session;
    }

    /**
     * The update a silent chat gets while its factory step's run is in this state.
     *
     * @param array<string, mixed> $runAttributes
     */
    private function stillWorkingUpdateWhileTheRunIs(
        HarnessStatusEnum $status,
        array $runAttributes,
        ?int $nudgedMinutesAgo = null,
        ?HarnessTick $running = null
    ): string {
        [$plan, $pm, $session] = $this->plannedInAConversation();
        [, $run] = $this->factoryStepWithItsRun($plan);
        $runSession = $this->runSession($run, $status, $runAttributes);

        if ($running !== null) {
            RunningStep::record($runSession, $running);
        }

        if ($nudgedMinutesAgo !== null) {
            $runSession->set(
                RecoverSilentHarnessRunAction::NUDGED_AT,
                now()->subMinutes($nudgedMinutesAgo)->getTimestampMs()
            );
        }

        $this->saidInTheChat($this->conversationFor($pm, $session->uuid), minutesAgo: 4);

        new PostStillWorkingUpdateJob($session)->handle();

        return (string) $this->lastMessageOn($session->channel_id)?->message['content'];
    }

    private function tickRunning(string $tool, int $minutesAgo, string $activity): HarnessTick
    {
        return new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(),
            activity: $activity,
            runningTool: $tool,
            runningToolSince: now()->subMinutes($minutesAgo)->getTimestamp(),
        );
    }

    private function runningTask(Plan $plan, int $startedMinutesAgo): Task
    {
        $task = $this->makeTask($plan, TaskStatusEnum::IN_PROGRESS);
        $task->agent_id = $plan->agent_id;
        $task->started_at = now()->subMinutes($startedMinutesAgo);
        $task->saveOrFail();

        return $task;
    }

    private function saidInTheChat(string $conversationId, int $minutesAgo): void
    {
        DB::connection('intelligence')->table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $conversationId,
            'user_id' => $this->human()->getId(),
            'agent' => 'Test\\Stub\\Handler',
            'role' => 'assistant',
            'content' => 'On it.',
            'attachments' => '[]',
            'usage' => '[]',
            'meta' => '[]',
            'status' => 'completed',
            'created_at' => now()->subMinutes($minutesAgo),
            'updated_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    private function lastMessageOn(?int $channelId): ?Message
    {
        /** @var Channel|null $channel */
        $channel = Channel::query()->where('id', $channelId)->first();

        return $channel?->messages()->orderByDesc('messages.id')->first();
    }

    private function human(): Users
    {
        return static::$cachedUser;
    }
}
