<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Exceptions\StructuredReadCutOffException;
use Kanvas\Intelligence\Agents\Jobs\WakeAgentInSessionJob;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SetMeetingRoutingAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\SignalReviewApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\NervousSystem\Project\Actions\AddProjectMemberAction;
use Kanvas\NervousSystem\Project\Enums\ProjectMemberRoleEnum;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Laravel\Ai\StructuredAnonymousAgent;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

class ProcessOrchestratorSignalJobTest extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'hr', 'intelligence', 'social', 'workflow'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeFileStorage();
        Bus::fake();
    }

    /**
     * @return array{0: Apps, 1: Companies, 2: Users}
     */
    private function context(): array
    {
        $app = app(Apps::class);
        /** @var Users $user */
        $user = auth()->user();

        return [$app, $user->getCurrentCompany(), $user];
    }

    public function testForwardsToProjectWhenAttendeeIsAMember(): void
    {
        Bus::fake([WakeAgentForProjectJob::class]);

        [$app, $company, $user] = $this->context();
        $acme = $this->makeProject($app, $company, $user, 'Acme');
        $member = Users::factory()->create(['email' => 'greg@acme.io']);
        new AddProjectMemberAction(project: $acme, role: ProjectMemberRoleEnum::CONTRIBUTOR, user: $member)->execute();

        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'read_ai']);

        $payload = [
            'session_id' => 'sess_fwd',
            'title' => 'Acme rollout',
            'participants' => [['name' => 'Greg', 'email' => 'greg@acme.io']],
            'transcript' => ['speaker_blocks' => [['speaker' => ['name' => 'Greg'], 'words' => 'Ship Friday.']]],
        ];

        // No LLM fake — a sole deterministic member match forwards without the classifier.
        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertSame('routed', $result['status']);
        $this->assertSame((int) $acme->id, (int) $result['project_id']);

        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.routed',
            'source_entity_id' => $acme->id,
        ], 'intelligence');
    }

    public function testInternalHostAndUnknownGuestProduceOneSharedReviewEvenOnReplay(): void
    {
        [$app, $company, $user] = $this->context();
        $inbox = $this->makeProject($app, $company, $user, 'Inbox');
        $target = $this->makeProject($app, $company, $user, 'First');
        $this->makeProject($app, $company, $user, 'Second');
        $receiver = $this->orchestratorReceiver($app, $company, $user, [
            'signal_source' => 'read_ai',
            'inbox_project_id' => $inbox->getId(),
            'orchestrator_agent_id' => $inbox->agent_id,
            'internal_domains' => ['staff.example.test'],
            'destinations' => ['lead', 'project'],
        ]);
        $payload = $this->meetingPayload(['host@staff.example.test']);
        $payload['participants'][] = ['name' => 'Guest', 'email' => null];
        $payload['transcript']['speaker_blocks'][0]['words'] = str_repeat('Two topics. ', 200);
        StructuredRead::fake([['segments' => [
            ['title' => 'Topic one', 'content' => 'Needs review.'],
            ['title' => 'Topic two', 'content' => 'Needs confirmation.'],
        ]]]);
        StructuredAnonymousAgent::fake([
            ['candidate' => 'none', 'confidence' => 0, 'reason' => 'Unknown'],
            ['candidate' => 'project:' . $target->getId(), 'confidence' => 0.5, 'reason' => 'Possible'],
        ]);
        $call = $this->callFor($receiver, $payload);
        $result = new ProcessOrchestratorSignalJob($call)->execute();
        $this->assertSame(['triage', 'approval'], array_column($result['results'], 'status'));
        $ids = array_unique(array_column($result['results'], 'approval_message_id'));
        $this->assertCount(1, $ids);
        $message = Message::query()->findOrFail($ids[0]);
        $this->assertCount(1, $message->files);
        $this->assertNotNull($message->pendingApproval());
        $this->assertCount(2, $message->message['approval']['context']['items']);
        $again = new ProcessOrchestratorSignalJob($call)->execute();
        $this->assertSame($result['results'], $again['results']);
        $this->assertCount(2, SignalReview::query()->findOrFail($result['results'][0]['review_id'])->items);
    }

    public function testFansOutAcrossProjectsWhenSignalCoversDistinctTopics(): void
    {
        Bus::fake([WakeAgentForProjectJob::class]);

        [$app, $company, $user] = $this->context();
        $acme = $this->makeProject($app, $company, $user, 'Acme');
        $beta = $this->makeProject($app, $company, $user, 'Beta');

        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'read_ai']);

        // Two candidate projects → the job segments the signal (1 call), then classifies each segment.
        StructuredRead::fake([
            ['segments' => [
                ['title' => 'Acme launch', 'content' => 'Acme rollout ships Friday; design owns the banner.'],
                ['title' => 'Beta pricing', 'content' => 'Beta pricing tiers need finance sign-off next week.'],
            ]],
        ]);
        StructuredAnonymousAgent::fake([
            ['candidate' => 'project:' . $acme->id, 'confidence' => 0.9, 'reason' => 'Acme topic'],
            ['candidate' => 'project:' . $beta->id, 'confidence' => 0.9, 'reason' => 'Beta topic'],
        ]);

        // Content must clear the segmenter's min-length gate.
        $longWords = str_repeat('We covered two separate initiatives across the leadership sync today. ', 40);

        $payload = [
            'session_id' => 'sess_fanout',
            'title' => 'Leadership sync',
            'participants' => [['name' => 'Exec', 'email' => 'exec@nomatch.io']],
            'transcript' => ['speaker_blocks' => [['speaker' => ['name' => 'Exec'], 'words' => $longWords]]],
        ];

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertSame('fan_out', $result['status']);
        $this->assertSame(2, $result['segments']);
        $this->assertSame(2, $result['projects']);

        // Each project received its own topic.
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.routed',
            'source_entity_id' => $acme->id,
        ], 'intelligence');
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.routed',
            'source_entity_id' => $beta->id,
        ], 'intelligence');
    }

    public function testASegmentationCutOffRoutesTheWholeSignalAndSaysSo(): void
    {
        Bus::fake([WakeAgentForProjectJob::class]);

        [$app, $company, $user] = $this->context();
        $acme = $this->makeProject($app, $company, $user, 'Acme');
        $this->makeProject($app, $company, $user, 'Beta');

        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'read_ai']);

        StructuredRead::fake(fn () => throw new StructuredReadCutOffException(StructuredRead::MAX_OUTPUT_TOKENS));
        StructuredAnonymousAgent::fake([
            ['candidate' => 'project:' . $acme->id, 'confidence' => 0.9, 'reason' => 'Acme topic'],
        ]);

        $payload = [
            'session_id' => 'sess_cut_off',
            'title' => 'Leadership sync',
            'participants' => [['name' => 'Exec', 'email' => 'exec@nomatch.io']],
            'transcript' => ['speaker_blocks' => [[
                'speaker' => ['name' => 'Exec'],
                'words' => str_repeat('We covered two separate initiatives across the leadership sync today. ', 40),
            ]]],
        ];

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertNotSame('fan_out', $result['status']);
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.segmentation_cut_off',
            'apps_id' => $app->getId(),
        ], 'intelligence');
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.routed',
            'source_entity_id' => $acme->id,
        ], 'intelligence');
    }

    public function testFallsBackToAnotherAdapterWhenConfiguredSourceCannotParse(): void
    {
        Bus::fake([WakeAgentForProjectJob::class]);

        [$app, $company, $user] = $this->context();
        $acme = $this->makeProject($app, $company, $user, 'Acme');

        // Receiver pinned to read_ai, but the payload is a plain transcript → read_ai yields empty,
        // so the best-effort probe falls back to the plain adapter instead of ignoring the signal.
        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'read_ai']);

        StructuredAnonymousAgent::fake([[
            'candidate' => 'project:' . $acme->id,
            'confidence' => 0.9,
            'reason' => 'Acme',
        ]]);

        $payload = [
            'type' => 'transcript',
            'transcript' => "Acme sync\nFri, Jul 24, 2026\n\n0:05 - Greg\nLet's ship the Acme rollout Friday.\n",
        ];

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertSame('routed', $result['status']);
        $this->assertSame((int) $acme->id, (int) $result['project_id']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnmatchedErrorReportWaitsInInbox(bool $hasCandidate): void
    {
        $app = app(Apps::class);
        $company = $this->freshCompany();
        $user = $this->testUser();
        $inbox = $this->makeProject(
            $app,
            $company,
            $user,
            'Inbox'
        );
        $receiver = $this->orchestratorReceiver(
            $app,
            $company,
            $user,
            [
                'signal_source' => 'sentry',
                'inbox_project_id' => $inbox->getId(),
                'orchestrator_agent_id' => $inbox->agent_id,
            ]
        );
        if ($hasCandidate) {
            $this->makeProject(
                $app,
                $company,
                $user,
                'Acme'
            );
            StructuredAnonymousAgent::fake([['candidate' => 'none', 'confidence' => 0.0, 'reason' => 'No match.']]);
        }

        $payload = ['action' => 'created', 'data' => ['issue' => ['id' => '123', 'title' => 'Unknown error']]];
        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertSame('triage', $result['status']);
        $this->assertNull($result['suggested_project_id']);
        $message = Message::getById($result['approval_message_id'], $app);
        $this->assertTrue($message->channels->contains($inbox->defaultChannel));
        $this->assertTrue($message->isLocked());
        $this->assertSame('error_report', $message->message['approval']['context']['items'][0]['ingest_type']);
    }

    public function testHoldsWhenClassifierReturnsNoProject(): void
    {
        [$app, $company, $user] = $this->context();
        $this->makeProject($app, $company, $user, 'Acme');

        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'read_ai']);

        // No member overlap → classifier runs; it decides no project fits.
        StructuredAnonymousAgent::fake([[
            'candidate' => 'none',
            'confidence' => 0.0,
            'reason' => 'Internal FYI, no project.',
        ]]);

        $payload = [
            'session_id' => 'sess_drop',
            'title' => 'Team lunch',
            'participants' => [['name' => 'Someone', 'email' => 'someone@ourco.com']],
            'transcript' => ['speaker_blocks' => [['speaker' => ['name' => 'X'], 'words' => 'Lunch at noon.']]],
        ];

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertSame('escalation_pending', $result['status']);
        // The drop result carries the "why" so a human reading it knows the reason.
        $this->assertSame('no_selection', $result['reason']);
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.escalation_pending',
        ], 'intelligence');
    }

    public function testPostsProcessedSignalFeedLineToInbox(): void
    {
        Bus::fake([WakeAgentForProjectJob::class]);

        [$app, $company, $user] = $this->context();
        $acme = $this->makeProject($app, $company, $user, 'Acme');
        $inbox = $this->makeProject($app, $company, $user, 'Inbox');
        $member = Users::factory()->create(['email' => 'greg@acme.io']);
        new AddProjectMemberAction(project: $acme, role: ProjectMemberRoleEnum::CONTRIBUTOR, user: $member)->execute();

        $receiver = $this->orchestratorReceiver($app, $company, $user, [
            'signal_source' => 'read_ai',
            'inbox_project_id' => (int) $inbox->id,
            'orchestrator_agent_id' => (int) $inbox->agent_id,
        ]);

        // Sole member match forwards to Acme (no LLM); the Inbox should get a one-line "routed" feed entry.
        $payload = [
            'session_id' => 'sess_feed',
            'title' => 'Acme rollout',
            'participants' => [['name' => 'Greg', 'email' => 'greg@acme.io']],
            'transcript' => ['speaker_blocks' => [['speaker' => ['name' => 'Greg'], 'words' => 'Ship Friday.']]],
        ];

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();
        $this->assertSame('routed', $result['status']);

        $feed = Message::query()
            ->whereHas('channels', fn ($q) => $q->where('channels.id', $inbox->defaultChannel->getId()))
            ->get()
            ->first(fn (Message $m) => str_contains((string) ($m->message['content'] ?? ''), 'routed to Acme'));

        $this->assertNotNull($feed, 'a processed-signal feed line should land in the Inbox channel');
        $this->assertStringContainsString('📥', (string) $feed->message['content']);
    }

    public function testApprovalEscalatesToInboxAsLockedRequest(): void
    {
        [$app, $company, $user] = $this->context();
        $target = $this->makeProject($app, $company, $user, 'Acme');
        $inbox = $this->makeProject($app, $company, $user, 'Inbox');

        $receiver = $this->orchestratorReceiver($app, $company, $user, [
            'signal_source' => 'read_ai',
            'inbox_project_id' => (int) $inbox->id,
            'orchestrator_agent_id' => (int) $inbox->agent_id,
        ]);

        // No member overlap → classifier runs; mid-confidence → APPROVAL suggesting $target.
        StructuredAnonymousAgent::fake([[
            'candidate' => 'project:' . $target->id,
            'confidence' => 0.55,
            'reason' => 'probably Acme',
        ]]);

        $payload = [
            'session_id' => 'sess_appr',
            'title' => 'Ambiguous sync',
            'participants' => [['name' => 'Someone', 'email' => 'someone@nowhere.io']],
            'transcript' => ['speaker_blocks' => [['speaker' => ['name' => 'X'], 'words' => 'Some discussion.']]],
        ];

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $payload))->execute();

        $this->assertSame('approval', $result['status']);
        $this->assertSame((int) $target->id, (int) $result['suggested_project_id']);

        // A LOCKED approval request landed in the Inbox, naming the routing handler + suggested project.
        $message = Message::query()->where('id', $result['approval_message_id'])->first();
        $this->assertNotNull($message);
        $this->assertTrue($message->isLocked());
        $this->assertSame(SignalReviewApprovalHandler::class, $message->message['approval']['handler']);
        $this->assertSame((int) $target->id, (int) $message->message['approval']['context']['items'][0]['suggested_project_id']);
    }

    public function testErrorsWhenReceiverHasNoValidSource(): void
    {
        [$app, $company, $user] = $this->context();
        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'bogus']);

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, ['session_id' => 'x']))->execute();

        $this->assertSame('error', $result['status']);
    }

    public function testIgnoresEmptyContent(): void
    {
        [$app, $company, $user] = $this->context();
        $receiver = $this->orchestratorReceiver($app, $company, $user, ['signal_source' => 'read_ai']);

        // Valid source, but no transcript/summary → nothing to route.
        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, ['session_id' => 'x', 'title' => 'Empty']))->execute();

        $this->assertSame('ignored', $result['status']);
    }

    public function testALeadMeetingIsRoutedToTheSalesManager(): void
    {
        Bus::fake([WakeAgentInSessionJob::class, WakeAgentForProjectJob::class]);

        $company = $this->freshCompany();
        $staff = Users::factory()->create(['email' => $this->uniqueEmail('ourco-test.io')]);
        $this->employee($company, $staff);
        $salesManager = $this->agentOfType($company, SalesManagerAgent::class);
        $buyer = $this->uniqueEmail();
        $lead = $this->lead($company, $this->person($company, $buyer));

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            [
                'signal_source' => 'read_ai',
                'destinations' => ['lead', 'organization', 'project'],
            ],
        );

        // No LLM fake — the staff attendee is filtered out and the buyer's one open lead forwards alone.
        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$staff->email, $buyer])))->execute();

        $this->assertSame('routed', $result['status']);
        $this->assertSame($lead->getId(), $result['lead_id']);
        $this->assertSame($salesManager->getId(), $result['agent_id']);
        Bus::assertDispatched(WakeAgentInSessionJob::class);

        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.routed',
            'source_entity_type' => Lead::class,
            'source_entity_id' => $lead->getId(),
        ], 'intelligence');
    }

    public function testADealMeetingIsRoutedToTheSalesManager(): void
    {
        Bus::fake([WakeAgentInSessionJob::class, WakeAgentForProjectJob::class]);

        $company = $this->freshCompany();
        $salesManager = $this->agentOfType($company, SalesManagerAgent::class);
        $buyer = $this->uniqueEmail();
        $person = $this->person($company, $buyer);
        $deal = $this->deal($company, $person, convertedFrom: $this->lead($company, $person));

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            [
                'signal_source' => 'read_ai',
                'destinations' => ['deal', 'lead', 'organization', 'project'],
            ],
        );

        // No LLM fake — the lead the deal came from is not a second candidate, so the deal forwards alone.
        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$buyer])))
            ->execute();

        $this->assertSame('routed', $result['status']);
        $this->assertSame($deal->getId(), $result['deal_id']);
        $this->assertSame($salesManager->getId(), $result['agent_id']);
        Bus::assertDispatched(WakeAgentInSessionJob::class);

        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.routed',
            'source_entity_type' => Deal::class,
            'source_entity_id' => $deal->getId(),
        ], 'intelligence');
    }

    public function testAReceiverTheIntegrationSwitchedOnBeforeDealsExistedRoutesToADeal(): void
    {
        Bus::fake();

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $buyer = $this->uniqueEmail();
        $deal = $this->deal($company, $this->person($company, $buyer));

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            [
                'signal_source' => 'read_ai',
                'destinations' => ['lead', 'organization', 'project'],
                SetMeetingRoutingAction::SET_BY_INTEGRATION => true,
            ],
        );

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$buyer])))
            ->execute();

        $this->assertSame('routed', $result['status']);
        $this->assertSame($deal->getId(), $result['deal_id']);
    }

    public function testAHandSetListWithoutDealsNeverRoutesToADeal(): void
    {
        Bus::fake();

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $buyer = $this->uniqueEmail();
        $this->deal($company, $this->person($company, $buyer));

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            [
                'signal_source' => 'read_ai',
                'destinations' => ['lead', 'organization', 'project'],
            ],
        );

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$buyer])))
            ->execute();

        $this->assertArrayNotHasKey('deal_id', $result);
        Bus::assertNotDispatched(WakeAgentInSessionJob::class);
    }

    public function testALeadMeetingWithNoSalesManagerIsHeld(): void
    {
        Bus::fake();

        $company = $this->freshCompany();
        $buyer = $this->uniqueEmail();
        $lead = $this->lead($company, $this->person($company, $buyer));

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            [
                'signal_source' => 'read_ai',
                'destinations' => ['lead'],
            ],
        );

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$buyer])))->execute();

        $this->assertSame('escalation_pending', $result['status']);
        Bus::assertNotDispatched(WakeAgentInSessionJob::class);
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.escalation_pending',
        ], 'intelligence');
    }

    public function testAnInternalMeetingWithNoConfidentProjectIsTriaged(): void
    {
        $company = $this->freshCompany();
        $staff = Users::factory()->create(['email' => $this->uniqueEmail('ourco-test.io')]);
        $this->employee($company, $staff);
        $project = $this->makeProject(
            app(Apps::class),
            $company,
            $this->testUser(),
            'Website',
        );

        StructuredAnonymousAgent::fake([[
            'candidate' => 'project:' . $project->id,
            'confidence' => 0.2,
            'reason' => 'Weak guess.',
        ]]);

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            [
                'signal_source' => 'read_ai',
                'destinations' => ['lead', 'organization', 'project'],
            ],
        );

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$staff->email])))->execute();

        $this->assertSame('escalation_pending', $result['status']);
        $this->assertSame('triage', $result['reason']);
    }

    public function testAProjectsOnlyReceiverNeverRoutesToALead(): void
    {
        $company = $this->freshCompany();
        $buyer = $this->uniqueEmail();
        $this->agentOfType($company, SalesManagerAgent::class);
        $this->lead($company, $this->person($company, $buyer));

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            ['signal_source' => 'read_ai'],
        );

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->meetingPayload([$buyer])))->execute();

        $this->assertSame('escalation_pending', $result['status']);
        $this->assertArrayNotHasKey('lead_id', $result);
    }
}
