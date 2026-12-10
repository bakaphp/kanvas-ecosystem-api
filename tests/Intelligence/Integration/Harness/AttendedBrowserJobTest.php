<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\CollectSessionOutputFilesAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DeliverSessionFilesAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessDiff;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\RelayHarnessEventsJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\AgentBrowserProfile;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningTurnStatus;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Actions\Chat\RelayToAttendedJobAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\RunBrowserJobTool;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\Intelligence\Integration\Harness\Concerns\FakesHarnessTransport;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

class AttendedBrowserJobTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use FakesHarnessTransport;
    use MakesPlans;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testAMessageWhileTheJobRunsSteersIt(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $this->attendedJob($agent, $conversation, HarnessStatusEnum::RUNNING);
        $transport = $this->transport();

        $reply = $this->say(
            $agent,
            $conversation,
            'also add phone numbers',
            $transport
        );

        $this->assertSame('Added to the current turn.', $reply);
        $this->assertSame(
            ['POST', '/api/session/ses_job/prompt', ['text' => 'also add phone numbers', 'delivery' => 'steer']],
            $transport->requests[0]
        );
    }

    /**
     * The agent reads a mid-turn message only when its step ends, so the person is told at once what it
     * is on — from what the poller last saw, with no second read of the runtime in their request.
     */
    public function testAMessageMidTurnIsAnsweredWithWhatTheJobIsDoing(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $job = $this->attendedJob($agent, $conversation, HarnessStatusEnum::RUNNING);
        $transport = $this->transport();
        RunningTurnStatus::remember($job, new HarnessTick(
            HarnessStatusEnum::RUNNING,
            new HarnessUsage(),
            activity: 'reading the results table',
        ));

        $reply = $this->say(
            $agent,
            $conversation,
            'how is it going?',
            $transport
        );

        $this->assertStringContainsString('Now: reading the results table', $reply);
        $this->assertStringContainsString('Send `stop` to stop it now.', $reply);
        $this->assertCount(1, $transport->requests);

        RunningTurnStatus::remember($job, new HarnessTick(HarnessStatusEnum::IDLE, new HarnessUsage()));
        $this->assertNull(RunningTurnStatus::recall($job));
    }

    /**
     * The 2-step code: the job asked through a form, and the person's next message is the answer.
     */
    public function testTheNextMessageAnswersTheJobsQuestion(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $job = $this->attendedJob($agent, $conversation, HarnessStatusEnum::AWAITING_ANSWER);
        $transport = $this->transport([
            'form' => ['data' => [[
                'id' => 'frm_code',
                'title' => 'Verification code',
                'fields' => [['key' => 'q0', 'title' => 'Code', 'type' => 'string']],
            ]]],
        ]);

        $reply = $this->say(
            $agent,
            $conversation,
            '482913',
            $transport
        );

        $this->assertSame('Answer sent.', $reply);
        $this->assertContains('/api/session/ses_job/form/frm_code/reply', array_column($transport->requests, 1));
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $job->refresh()->status);
    }

    public function testStopCancelsTheJob(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $job = $this->attendedJob($agent, $conversation, HarnessStatusEnum::RUNNING);

        $reply = $this->say(
            $agent,
            $conversation,
            'Stop',
            $this->transport()
        );

        $this->assertSame('Stopped. Anything it already saved is kept.', $reply);
        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $job->refresh()->status);
        $this->assertNull(AgentTaskSession::liveAttendedBy($agent, $conversation));
    }

    public function testAJobStillStartingSaysSoInsteadOfLosingTheMessage(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $this->attendedJob(
            $agent,
            $conversation,
            HarnessStatusEnum::STARTING,
            ['endpoint' => null]
        );
        $transport = $this->transport();

        $reply = $this->say(
            $agent,
            $conversation,
            'use the 2025 data too',
            $transport
        );

        $this->assertStringContainsString('still starting', $reply);
        $this->assertSame([], $transport->requests);
    }

    /**
     * Only the conversation that started the job talks to it, and only while it is live.
     */
    public function testMessagesReachOnlyALiveJobOfThisConversation(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $other = $this->conversation($agent);
        $this->attendedJob($agent, $other, HarnessStatusEnum::RUNNING);
        $this->attendedJob($agent, $conversation, HarnessStatusEnum::COMPLETED);

        $reply = $this->say(
            $agent,
            $conversation,
            'hello',
            $this->transport()
        );

        $this->assertNull($reply);
    }

    public function testTheKernelHandsThePersonsMessageToTheirJobInsteadOfTheModel(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $this->attendedJob(
            $agent,
            $conversation,
            HarnessStatusEnum::STARTING,
            ['endpoint' => null]
        );

        $reply = new AgentChatKernel(
            agent: $agent,
            session: $conversation,
            message: 'use the 2025 data too',
            user: $this->user(),
            persistConversation: false,
        )->execute();

        $this->assertStringContainsString('still starting', $reply);
    }

    public function testTheJobsQuestionIsAskedInTheConversationNotOnTheBoard(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $this->saveTheTurnThatStartedIt($agent, $conversation);
        $plan = $this->makePlan([
            'created_by_agent_id' => $agent->getId(),
            'origin_session_id' => $conversation->getId(),
        ], $agent);
        $job = $this->attendedJob(
            $agent,
            $conversation,
            HarnessStatusEnum::AWAITING_ANSWER,
            ['plan_id' => $plan->getId()]
        );

        new AbsorbHarnessTickAction($job, new HarnessTick(
            HarnessStatusEnum::AWAITING_ANSWER,
            new HarnessUsage(),
            questions: [new HarnessQuestion(id: 'frm_code', title: 'CoStar sent a verification code. What is it?')],
        ))->execute();

        $this->assertContains(
            "❓ CoStar sent a verification code. What is it?\n\nReply here with your answer.",
            $this->transcript($agent, $conversation)
        );
    }

    public function testTheJobsNotesReachTheConversationAsTheyCome(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $this->saveTheTurnThatStartedIt($agent, $conversation);
        $plan = $this->makePlan([
            'created_by_agent_id' => $agent->getId(),
            'origin_session_id' => $conversation->getId(),
        ], $agent);
        $job = $this->attendedJob(
            $agent,
            $conversation,
            HarnessStatusEnum::RUNNING,
            ['plan_id' => $plan->getId()]
        );

        new AbsorbHarnessTickAction($job, new HarnessTick(
            HarnessStatusEnum::RUNNING,
            new HarnessUsage(),
            narration: ['155 comps found, exporting'],
        ))->execute();

        $this->assertContains('155 comps found, exporting', $this->transcript($agent, $conversation));
    }

    /**
     * A browser job's CSV is its answer, not a change to push: no approval, no failure, no retry.
     */
    public function testAFinishedBrowserJobWithFilesEndsAsDoneNotAsAPush(): void
    {
        // Finishing the task resumes the one it was delegated from and tells the asker; neither is this test.
        Bus::fake();
        Notification::fake();
        [$agent, $conversation] = $this->agentInConversation();
        [, $child, $job] = $this->delegatedCodingJob(branch: null, attributes: [
            'expects_changes' => false,
            'attended_session_id' => $conversation->getId(),
        ]);

        new FinalizeHarnessSessionAction(
            $job,
            $this->completedTick(),
            diff: new HarnessDiff([['file' => 'out/brokers.csv', 'additions' => 139, 'deletions' => 0]]),
        )->execute();

        $this->assertSame(HarnessStatusEnum::COMPLETED->value, $job->refresh()->status);
        $this->assertSame('ran', $child->refresh()->result['outcome'] ?? null);
    }

    /**
     * `.kanvas/send` lands files in `.kanvas/out`; the poller collects that folder and posts them into
     * the conversation as they arrive, not only at the end.
     */
    public function testBrowserJobFilesReachTheChatAsTheyArrive(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $this->saveTheTurnThatStartedIt($agent, $conversation);
        $plan = $this->makePlan([
            'created_by_agent_id' => $agent->getId(),
            'origin_session_id' => $conversation->getId(),
        ], $agent);
        $job = $this->attendedJob(
            $agent,
            $conversation,
            HarnessStatusEnum::RUNNING,
            ['plan_id' => $plan->getId(), 'users_id' => $this->user()->getId()]
        );

        $file = $this->storedFile('brokers.csv');

        $delivered = new class ($job, [$file]) extends DeliverSessionFilesAction {
            /** @param list<Filesystem> $files */
            public function __construct(
                private readonly AgentTaskSession $job,
                private readonly array $files
            ) {
                parent::__construct($job);
            }

            protected function collector(): CollectSessionOutputFilesAction
            {
                $files = $this->files;

                return new class ($this->job, $files) extends CollectSessionOutputFilesAction {
                    /** @param list<Filesystem> $files */
                    public function __construct(
                        AgentTaskSession $session,
                        private readonly array $files
                    ) {
                        parent::__construct($session);
                    }

                    public function execute(): array
                    {
                        return $this->files;
                    }
                };
            }
        };

        $returned = $delivered->execute();

        $this->assertSame([$file->getId()], array_map(static fn (Filesystem $f): int => $f->getId(), $returned));
        $this->assertStringContainsString(
            'brokers.csv — ' . $file->url,
            implode("\n", $this->transcript($agent, $conversation))
        );
    }

    /**
     * A factory task run is a chat too, but it reports to the agent that handed it the task: its files
     * stay for finalize instead of landing in the orchestrator's conversation.
     */
    public function testFilesAreDeliveredMidJobOnlyWhereAPersonIsWaiting(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        [, , $taskRun] = $this->delegatedCodingJob(attributes: ['chat_session_id' => $conversation->getId()]);

        $this->assertTrue(DeliverSessionFilesAction::appliesTo(
            $this->attendedJob($agent, $conversation, HarnessStatusEnum::RUNNING)
        ));
        $this->assertTrue(DeliverSessionFilesAction::appliesTo(
            $this->createTaskSession(attributes: ['chat_session_id' => $conversation->getId()])
        ));
        $this->assertFalse(DeliverSessionFilesAction::appliesTo($taskRun));
        $this->assertFalse(DeliverSessionFilesAction::appliesTo($this->createTaskSession()));
    }

    public function testAnAttendedJobIsPolledEveryTenSeconds(): void
    {
        [$agent, $conversation] = $this->agentInConversation();

        $attended = $this->attendedJob($agent, $conversation, HarnessStatusEnum::RUNNING);

        $this->assertSame(10, PollHarnessSessionJob::intervalFor($attended));
        $this->assertSame(60, PollHarnessSessionJob::intervalFor($this->createTaskSession()));
    }

    public function testTheLiveFeedStopsWithTheJob(): void
    {
        Queue::fake();
        [$agent, $conversation] = $this->agentInConversation();
        $job = $this->attendedJob($agent, $conversation, HarnessStatusEnum::COMPLETED);

        new RelayHarnessEventsJob(app(Apps::class), $job->getId())->handle();

        Queue::assertNotPushed(RelayHarnessEventsJob::class);
    }

    /**
     * A window that could not stream must not reconnect in a loop while the machine is away.
     */
    public function testAWindowThatCannotStreamWaitsBeforeTheNext(): void
    {
        Queue::fake();
        [$agent, $conversation] = $this->agentInConversation();
        $job = $this->attendedJob(
            $agent,
            $conversation,
            HarnessStatusEnum::RUNNING,
            ['endpoint' => null]
        );

        new RelayHarnessEventsJob(app(Apps::class), $job->getId())->handle();

        Queue::assertPushed(
            RelayHarnessEventsJob::class,
            static fn (RelayHarnessEventsJob $next): bool => $next->window === 2 && $next->delay !== null
        );
    }

    public function testTheToolRefusesASecondJobInTheSameConversation(): void
    {
        [$agent, $conversation] = $this->agentInConversation();
        $live = $this->attendedJob($agent, $conversation, HarnessStatusEnum::RUNNING);

        $result = new RunBrowserJobTool($agent, $conversation, $this->user())('pull broker emails');

        $this->assertSame('noop', $result['outcome'] ?? null);
        $this->assertSame($live->task_id, $result['job_id'] ?? null);
    }

    public function testTheToolNeedsAConversationToReportTo(): void
    {
        [$agent] = $this->agentInConversation();

        $result = new RunBrowserJobTool($agent)('pull broker emails');

        $this->assertFalse($result['success'] ?? true);
    }

    /**
     * @return array{0: Agent, 1: Session}
     */
    private function agentInConversation(): array
    {
        $agent = $this->makeAgent();
        $agent->set(AgentBrowserProfile::FIELD, 'Default');

        return [$agent, $this->conversation($agent)];
    }

    /**
     * What the kernel leaves behind once it saves the turn that started the job: the conversation's
     * channel and its transcript, both of which every later delivery is appended to. Another plan's
     * board stands in for the channel: any channel that is not this job's own board.
     */
    private function saveTheTurnThatStartedIt(Agent $agent, Session $conversation): void
    {
        $conversation->channel_id = (int) $this->makePlan(agent: $agent)->socialChannels()->value('channels.id');
        $conversation->saveOrFail();

        new KanvasConversationStore()->logTurn(
            userId: $this->user()->getId(),
            sessionId: (string) $conversation->uuid,
            agentClass: Agent::class,
            userMessage: 'brokers on retail deals near the mall',
            assistantResponse: 'On it.',
            agentId: $agent->getId(),
            participant: KanvasConversationStore::participantFor($conversation, $this->user(), $agent),
        );
    }

    private function conversation(Agent $agent): Session
    {
        return Session::create([
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'agents_id' => $agent->getId(),
            'uuid' => fake()->uuid(),
            'entity_namespace' => Users::class,
            'entity_id' => $this->user()->getId(),
            'user' => [],
            'content' => [],
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function attendedJob(
        Agent $agent,
        Session $conversation,
        HarnessStatusEnum $status,
        array $attributes = []
    ): AgentTaskSession {
        return $this->createTaskSession($status, [
            'agent_id' => $agent->getId(),
            'companies_id' => $agent->companies_id,
            'attended_session_id' => $conversation->getId(),
            'expects_changes' => false,
            'external_session_id' => 'ses_job',
            'endpoint' => 'http://127.0.0.1:4097',
            'port' => 4097,
            ...$attributes,
        ]);
    }

    private function say(
        Agent $agent,
        Session $conversation,
        string $message,
        HarnessTransport $transport
    ): ?string {
        return new RelayToAttendedJobAction($agent, $conversation, $message, $transport)->execute();
    }

    /**
     * @return list<string>
     */
    private function transcript(Agent $agent, Session $conversation): array
    {
        $conversationId = DB::connection('intelligence')->table('agent_conversations')
            ->where('agent_id', $agent->getId())
            ->where('title', $conversation->uuid)
            ->value('id');

        return DB::connection('intelligence')->table('agent_conversation_messages')
            ->where('conversation_id', $conversationId)
            ->pluck('content')
            ->map(static fn (mixed $content): string => (string) $content)
            ->all();
    }

    private function user(): Users
    {
        return static::$cachedUser;
    }

    private function storedFile(string $name): Filesystem
    {
        $file = new Filesystem();
        $file->apps_id = app(Apps::class)->getId();
        $file->companies_id = $this->user()->getCurrentCompany()->getId();
        $file->users_id = $this->user()->getId();
        $file->name = $name;
        $file->path = 'files/out/' . uniqid() . '-' . $name;
        $file->url = 'https://cdn.example.test/' . $file->path;
        $file->file_type = pathinfo($name, PATHINFO_EXTENSION);
        $file->size = '3';
        $file->is_deleted = 0;
        $file->saveOrFail();

        return $file;
    }
}
