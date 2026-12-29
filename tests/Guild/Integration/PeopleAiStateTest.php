<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Baka\Contracts\AppInterface;
use Bouncer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Zoho\Workflows\ZohoPullLeadActivity;
use Kanvas\Guild\Customers\Actions\Communication\ApplyDoNotContactAction;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAiStateAction;
use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\PeopleAiContextEnum;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Jobs\ReconcilePeopleAiStateJob;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadReceiver;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Guild\Leads\Services\CrmLeadSourceSynchronizer;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SetLeadAiModeTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpPlanTool;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Actions\SetLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Workflow\Support\WatchesWorkflowEvents;
use UnexpectedValueException;

/**
 * Serial: the setting that turns the feature on lives in Redis, which every paratest process shares.
 */
#[Group('serial')]
final class PeopleAiStateTest extends TestCase
{
    use DatabaseTransactions;
    use WatchesWorkflowEvents;

    protected array $connectionsToTransact = [
        'mysql',
        'crm',
        'ecosystem',
        'social',
        'intelligence',
        'workflow',
    ];

    private const string MUTATION = 'mutation ($id: ID!, $input: PeopleAiStateInput!) {
        updatePeopleAiState(people_id: $id, input: $input) {
            revision context aiMode followUp currentLead { id }
        }
    }';

    private const string QUERY = 'query ($id: Mixed) {
        peoples(where: { column: ID, operator: EQ, value: $id }) {
            data { aiState { aiMode followUp currentLead { id } } }
        }
    }';

    private Apps $kanvasApp;
    private People $people;
    private PeopleAiStateService $service;

    /** @var list<string> */
    private array $restoredSettings = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([ReconcilePeopleAiStateJob::class]);

        $this->kanvasApp = app(Apps::class);
        $this->service = new PeopleAiStateService();
        $this->people = $this->person();
        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, true);
    }

    public function testAPersonIsNotEnrolledUntilSomethingWritesTheirState(): void
    {
        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, false);
        $lead = $this->openLead();
        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::SUPPORT->value);
        $lead->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);

        $this->assertNull($this->people->aiState());
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $lead->resolveAiMode());

        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, true);
        $this->assertNull($this->people->aiState(), 'turning the app on enrolls nobody by itself');

        $state = new UpdatePeopleAiStateAction($this->people)->execute();

        $this->assertSame($lead->getId(), $state->currentLeadId);
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $state->aiMode, 'a hand-picked mode survives enrollment');
        $this->assertTrue($state->aiModeManual);
    }

    public function testACompanyTurnsTheSettingOnForItselfWithTheAppOff(): void
    {
        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, false);
        $this->setting($this->people->company, PeopleAiStateService::FLAG, true);

        $lead = $this->openLead();
        $this->assertSame($lead->getId(), $this->people->aiState()?->currentLeadId, 'a new lead enrolls the person');

        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_SUPPORT->value)->execute();
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $this->people->aiState()->aiMode);
        $this->assertNull($lead->get(IntelligenceConfigurationEnum::AI_MODE->value), 'nothing is copied to the lead');
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $lead->resolveAiMode(), 'the lead answers from the person');

        $this->graphQL(self::MUTATION, ['id' => $this->people->getId(), 'input' => ['ai_mode' => 'IDLE']])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.updatePeopleAiState.aiMode', 'IDLE');
    }

    public function testTheSettingOnAnotherCompanyLeavesThisOneOnTheLead(): void
    {
        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, false);
        $other = Companies::factory()->create();
        $this->setting($other, PeopleAiStateService::FLAG, true);

        $this->assertTrue($this->service->isEnabled($this->kanvasApp, $other));
        $this->assertFalse($this->service->isEnabled($this->kanvasApp, $this->people->company));

        $lead = $this->openLead();
        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_SUPPORT->value)->execute();

        $this->assertNull($this->service->stored($this->people), 'nobody is enrolled where the setting is off');
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $lead->resolveAiMode());
    }

    public function testANewLeadDoesNotMoveTheCurrentLeadOrTheSettings(): void
    {
        $first = $this->openLead();
        $saved = $this->update(aiMode: IntelligenceModeEnum::IDLE);

        $second = $this->openLead();
        $second->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::FULL_ON->value);

        $state = $this->people->aiState();
        $this->assertSame($first->getId(), $state->currentLeadId);
        $this->assertSame($saved->revision, $state->revision);
        $this->assertTrue($second->isAiMuted(), 'a lead cannot override what the person saved');
        $this->assertTrue($first->isAiMuted());
        // Two inquiries, one CRM check: the job is unique per person until it starts.
        Queue::assertPushed(ReconcilePeopleAiStateJob::class, 1);
    }

    public function testClosingTheCurrentLeadHandsOverToTheNewestOpenLeadAndEndsManualChoices(): void
    {
        $first = $this->openLead();
        $second = $this->openLead();
        $this->update(aiMode: IntelligenceModeEnum::IDLE);

        $this->close($second);
        $this->assertSame(
            $first->getId(),
            $this->people->aiState()->currentLeadId,
            'another lead closing changes nothing'
        );

        $third = $this->openLead();
        $this->close($first);

        $state = $this->people->aiState();
        $this->assertSame($third->getId(), $state->currentLeadId);
        $this->assertFalse($state->aiModeManual);
        $this->assertSame(IntelligenceModeEnum::FULL_ON, $state->aiMode);
        $this->assertSame($state->aiMode, $first->resolveAiMode(), 'the closed lead reads the person too');
    }

    public function testWithNoOpenLeadTheCompanyDefaultsApply(): void
    {
        $this->setting($this->people->company, PeopleAiStateService::CLOSED_DEFAULTS, [
            'ai_mode' => IntelligenceModeEnum::SUPPORT->value,
            'ai_follow_up' => false,
        ]);

        $noLead = new UpdatePeopleAiStateAction($this->people)->execute();
        $this->assertSame(PeopleAiContextEnum::NO_LEAD, $noLead->context);
        $this->assertSame(IntelligenceModeEnum::IDLE, $noLead->aiMode, 'an unset pair stays quiet');

        $lead = $this->openLead();
        $this->close($lead);

        $closed = $this->people->aiState();
        $this->assertSame(PeopleAiContextEnum::CLOSED, $closed->context);
        $this->assertNull($closed->currentLeadId);
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $closed->aiMode);

        $lead->softDelete();
        $this->assertSame(
            PeopleAiContextEnum::NO_LEAD,
            $this->people->aiState()->context,
            'a removed lead is not history'
        );
    }

    public function testAReassignedLeadLeavesItsSettingsBehind(): void
    {
        $lead = $this->openLead();
        $this->update(aiMode: IntelligenceModeEnum::IDLE);
        $other = $this->person();

        $lead->people_id = $other->getId();
        $lead->saveOrFail();

        $this->assertSame(PeopleAiContextEnum::NO_LEAD, $this->people->aiState()->context);
        $this->assertSame($lead->getId(), $other->aiState()->currentLeadId);
        $this->assertFalse($other->aiState()->aiModeManual);
    }

    public function testAnEditChangesOnlyWhatWasSentAndRepeatingItIsSilent(): void
    {
        $lead = $this->openLead();
        $enrolled = new UpdatePeopleAiStateAction($this->people)->execute();

        $state = $this->update(aiMode: IntelligenceModeEnum::IDLE);
        $this->assertSame($enrolled->followUp, $state->followUp);
        $this->assertFalse($state->followUpManual);
        $this->assertSame($enrolled->revision + 1, $state->revision);

        $this->assertSame($state->revision, $this->update(aiMode: IntelligenceModeEnum::IDLE)->revision);

        $this->assertSame(
            ['Sally Mode set to IDLE'],
            $this->aiControlNotes($lead->systemNotes()->first())->all(),
            'one note for the one change, none for the repeat'
        );
        $this->assertSame(
            ['enrolled', 'manual'],
            Event::query()
                ->where('event_type', 'people.ai.state.changed')
                ->where('source_entity_id', $this->people->getId())
                ->orderBy('id')
                ->get()
                ->map(fn (Event $event) => $event->payload['reason'])
                ->all(),
        );
    }

    public function testAFirstWriteNotesOnlyTheSettingThatWasPicked(): void
    {
        $this->assertNull($this->people->aiState(), 'no lead and no write has enrolled the person');

        $this->update(aiMode: IntelligenceModeEnum::SUPPORT);

        $this->assertSame(
            ['Sally Mode set to SUPPORT'],
            $this->aiControlNotes($this->people->findDefaultChannel())->all(),
            'the follow-up the enrollment applied is nobody\'s change'
        );
    }

    public function testAChangeIsNotedOnTheCurrentLeadTheWayALeadAlwaysWas(): void
    {
        $lead = $this->openLead();
        $this->update(aiMode: IntelligenceModeEnum::SUPPORT, followUp: true);
        $before = $this->aiControlNotes($lead->systemNotes()->first())->count();

        $this->update(aiMode: IntelligenceModeEnum::IDLE, followUp: false);

        $notes = $this->aiControlMessages($lead->systemNotes()->first())->slice($before)->values();
        $this->assertSame(
            ['Sally Mode set to IDLE', 'Follow-up disabled'],
            $notes->map(fn (Message $note) => data_get($note->message, 'content'))->all(),
            'the words both frontends draw their rows from'
        );

        $conversation = new PeopleChannelService()->findForPeople($this->people);
        $this->assertNotNull($conversation);

        foreach ($notes as $note) {
            $this->assertSame(1, (int) $note->is_public, 'the lead feeds read public messages only');
            $this->assertSame(auth()->id(), (int) $note->users_id, 'written as the person who made the change');
            $this->assertSame($lead->getId(), $note->entity(Lead::class)?->getId());
            $this->assertNull($note->entity(People::class), 'the person\'s agent does not read it');
            $this->assertTrue($conversation->messages()->whereKey($note->getId())->exists());
            $this->assertSame(
                [$lead->systemNotes()->first()->getId(), $conversation->getId()],
                $note->channels()->pluck('channels.id')->all(),
                'one message on the lead and in the conversation, the lead first'
            );
        }
    }

    public function testWithNoCurrentLeadTheNoteIsThePersonsAndAModeNobodyPickedIsNotNoted(): void
    {
        $lead = $this->openLead();
        $this->update(aiMode: IntelligenceModeEnum::SUPPORT, followUp: true);
        $onTheLead = $this->aiControlNotes($lead->systemNotes()->first())->count();

        $this->close($lead);

        $state = $this->people->aiState();
        $this->assertNull($state->currentLeadId);
        $this->assertSame(IntelligenceModeEnum::IDLE, $state->aiMode, 'the closed defaults turned the AI off');

        $default = $this->people->findDefaultChannel();
        $this->assertSame(['Follow-up disabled'], $this->aiControlNotes($default)->all());
        $this->assertCount($onTheLead, $this->aiControlNotes($lead->systemNotes()->first()));

        $note = $default->messages()->latest('messages.id')->firstOrFail();
        $this->assertSame(1, (int) $note->is_public);
        $this->assertSame($this->people->getId(), $note->entity(People::class)?->getId());
        $this->assertTrue(
            new PeopleChannelService()->findForPeople($this->people)->messages()->whereKey($note->getId())->exists()
        );
    }

    public function testFollowUpRunsOnTheCurrentLeadOnlyEvenWhenItPredatesTheStartDate(): void
    {
        $current = $this->openLead(['created_at' => now()->subDays(30)]);
        $other = $this->openLead(['created_at' => now()->subDays(30)]);
        $this->setting($this->people->company, 'lead_follow_up_start_date', now()->subDays(5)->toDateTimeString());

        $eligibility = new LeadFollowUpEligibilityService();
        $openLeadIds = fn (): array => $eligibility
            ->openLeads($this->kanvasApp, $this->people->company)
            ->where('people_id', $this->people->getId())
            ->pluck('id')
            ->all();

        $this->update(followUp: false);
        $this->assertSame([], $openLeadIds());

        $this->update(followUp: true);
        $this->assertSame(
            [$current->getId()],
            $openLeadIds(),
            'a hand-picked On lifts the start date for the current lead'
        );
        $this->assertFalse($eligibility->aiFollowUpDisabled($current));
        $this->assertTrue($eligibility->aiFollowUpDisabled($other));
    }

    public function testLeadTriggersWriteToThePerson(): void
    {
        $current = $this->openLead();
        $other = $this->openLead();
        $this->update(followUp: true);

        new ApplyAiModeAction($other, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
        $this->assertTrue($this->people->aiState()->followUp, 'follow-up is switched on the current lead only');

        new ApplyAiModeAction($current, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
        $this->assertFalse($this->people->aiState()->followUp);

        new ApplyAiModeAction($this->people, TriggersEnum::FOLLOW_UP_ON->value)->execute();
        $this->assertTrue($this->people->aiState()->followUp, 'a switch aimed at the person names no lead');

        new ApplyAiModeAction($other, TriggersEnum::MANUAL_SUPPORT->value)->execute();
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $this->people->aiState()->aiMode);
        $this->assertNull($other->get(IntelligenceConfigurationEnum::AI_MODE->value), 'nothing is copied to the lead');
    }

    public function testTurningTheAiOffOrFullOnCarriesFollowUpWithIt(): void
    {
        $lead = $this->openLead();
        $this->update(followUp: true);

        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_OFF->value)->execute();
        $state = $this->people->aiState();
        $this->assertSame(IntelligenceModeEnum::IDLE, $state->aiMode);
        $this->assertFalse($state->followUp);

        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_FON->value)->execute();
        $state = $this->people->aiState();
        $this->assertSame(IntelligenceModeEnum::FULL_ON, $state->aiMode);
        $this->assertTrue($state->followUp);
    }

    public function testAModeNobodyPickedStillFollowsTheLeadTypeByWorkingHours(): void
    {
        $type = LeadType::firstOrCreate(
            [
                'apps_id' => $this->people->apps_id,
                'companies_id' => $this->people->companies_id,
                'name' => 'Day Night ' . $this->people->getId(),
            ],
            ['description' => 'Day Night', 'is_active' => 1]
        );
        $type->config = [
            'ai_mode_open_default' => IntelligenceModeEnum::SUPPORT->value,
            'ai_mode_closed_default' => IntelligenceModeEnum::FULL_ON->value,
        ];
        $type->saveOrFail();

        $current = $this->openLead(['leads_types_id' => $type->getId()]);
        $other = $this->openLead();
        $this->update();

        $this->assertFalse($this->people->aiState()->aiModeManual);
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $current->resolveAiMode(isWithinWorkingHours: true));
        $this->assertSame(IntelligenceModeEnum::FULL_ON, $current->resolveAiMode(isWithinWorkingHours: false));
        $this->assertSame(
            IntelligenceModeEnum::FULL_ON,
            $other->resolveAiMode(isWithinWorkingHours: false),
            'every lead of the person follows the current lead\'s type'
        );

        $type->config = [
            'ai_mode_open_default' => IntelligenceModeEnum::APPROVAL->value,
            'ai_mode_closed_default' => IntelligenceModeEnum::APPROVAL->value,
        ];
        $type->saveOrFail();

        $this->assertNotSame(IntelligenceModeEnum::APPROVAL, $this->people->aiState()->aiMode);
        $this->graphQL(self::QUERY, ['id' => $this->people->getId()])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.peoples.data.0.aiState.aiMode', 'APPROVAL');

        $this->update(aiMode: IntelligenceModeEnum::IDLE);

        $this->assertSame(IntelligenceModeEnum::IDLE, $current->resolveAiMode(isWithinWorkingHours: false));
    }

    public function testAStopRequestMutesWithoutRewritingTheSavedChoice(): void
    {
        $lead = $this->openLead();
        $this->update(aiMode: IntelligenceModeEnum::FULL_ON);

        $this->people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 1);

        $this->assertTrue($lead->isAiMuted());
        $this->assertTrue($this->people->isAiMuted());
        $this->assertSame(IntelligenceModeEnum::FULL_ON, $this->people->aiState()->aiMode);
        $this->graphQL(self::QUERY, ['id' => $this->people->getId()])
            ->assertJsonPath('data.peoples.data.0.aiState.aiMode', 'IDLE');
    }

    public function testAStopRequestMutesAPersonWhoWasNeverEnrolled(): void
    {
        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, false);
        $lead = $this->openLead();
        $lead->set(IntelligenceConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::FULL_ON->value);
        $lead->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);
        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, true);

        new ApplyDoNotContactAction($this->people, LeadCommunicationChannelEnum::SMS->value, $lead)->execute();

        $this->assertTrue($lead->isAiMuted());
        $this->assertTrue($this->people->isAiMuted());
        $this->assertSame(IntelligenceModeEnum::FULL_ON, $this->people->aiState()->aiMode, 'the choice is kept');
    }

    public function testABrokenStateFailsInsteadOfFallingBackToTheLead(): void
    {
        $lead = $this->openLead();
        $this->people->set(PeopleAiState::FIELD, ['version' => 99]);

        $this->expectException(UnexpectedValueException::class);
        $lead->isAiMuted();
    }

    public function testTheStateSurvivesARedisCacheMiss(): void
    {
        $this->openLead();
        $saved = $this->update(aiMode: IntelligenceModeEnum::SUPPORT, followUp: false);

        Redis::del($this->people->getCustomFieldPrimaryKey());

        $this->assertTrue($saved->equals($this->people->aiState()));
    }

    public function testACrmCheckRunsOnTheCurrentLeadAndALeadItPullsQueuesNoSecondCheck(): void
    {
        $current = $this->openLead();
        Queue::assertPushed(ReconcilePeopleAiStateJob::class, 1);

        $synchronizer = $this->createMock(CrmLeadSourceSynchronizer::class);
        $synchronizer->method('canSync')->willReturn(true);
        $synchronizer->expects($this->once())
            ->method('sync')
            ->willReturnCallback(function (Lead $lead) use ($current): void {
                $this->assertSame($current->getId(), $lead->getId());
                $this->openLead();
            });

        new ReconcilePeopleAiStateJob($this->people)->handle($synchronizer);

        Queue::assertPushed(ReconcilePeopleAiStateJob::class, 1);
        $this->assertFalse(Context::hasHidden(ReconcilePeopleAiStateJob::RECONCILING));
    }

    public function testGraphQLReadsAndEditsThePersonState(): void
    {
        $lead = $this->openLead();
        $id = $this->people->getId();

        $this->graphQL(self::MUTATION, ['id' => $id, 'input' => ['ai_mode' => 'IDLE']])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.updatePeopleAiState.aiMode', 'IDLE')
            ->assertJsonPath('data.updatePeopleAiState.context', 'open')
            ->assertJsonPath('data.updatePeopleAiState.currentLead.id', (string) $lead->getId());

        $this->graphQL(self::QUERY, ['id' => $id])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.peoples.data.0.aiState.aiMode', 'IDLE')
            ->assertJsonPath('data.peoples.data.0.aiState.currentLead.id', (string) $lead->getId());

        foreach ([[], ['follow_up' => null]] as $input) {
            $this->assertNotEmpty(
                $this->graphQL(self::MUTATION, ['id' => $id, 'input' => $input])->json('errors')
            );
        }

        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, false);
        $this->assertNotEmpty(
            $this->graphQL(self::MUTATION, ['id' => $id, 'input' => ['ai_mode' => 'FULL_ON']])->json('errors'),
            'an app that is off refuses the edit'
        );
    }

    public function testAnotherRepsCustomerIsEditedOnlyByAManagerOrALeadOwner(): void
    {
        $this->openLead();
        $rep = $this->userWithRole(RolesEnums::USER->value);

        $this->assertFalse($this->service->canEdit($rep, $this->people));

        $managerRoles = [
            RolesEnums::MANAGER->value,
            RolesEnums::MANAGER_SINGULAR->value,
            NotifyLeadStakeholdersService::MANAGER_ROLE,
        ];

        foreach ($managerRoles as $role) {
            $this->assertTrue($this->service->canEdit($this->userWithRole($role), $this->people), $role);
        }

        $this->openLead(['leads_owner_id' => $rep->getId()]);

        $this->assertTrue($this->service->canEdit($rep, $this->people));
    }

    public function testTurningTheAiOffFromAnotherLeadAsksAboutThePlanOnTheCurrentOne(): void
    {
        $current = $this->openLead();
        $other = $this->openLead();
        $plan = new ManualFollowUpPlan(
            channel: 'sms',
            body: null,
            intervalMinutes: 60,
            maxAttempts: 2,
            startAt: now(),
            setAt: now(),
            setByUsersId: auth()->id(),
            prompt: 'Checking in',
        );
        new SetLeadFollowUpPlanAction($current, $plan, auth()->user())->execute();

        $asked = new SetLeadAiModeTool()
            ->withContext($other->app, $other->company, auth()->user())
            ->withTurn('thread', 'turn-1', 'Turn the AI off')
            ->__invoke(mode: 'off', lead_id: $other->getId());

        $this->assertSame('confirmation_required', $asked['status'], json_encode($asked));
        $this->assertStringContainsString("on lead {$current->getId()}", $asked['summary']);
        $this->assertFalse($current->refresh()->isAiMuted());
    }

    public function testTheAiCanBeTurnedOffWhenTheCurrentLeadWasDeleted(): void
    {
        $current = $this->openLead();
        $other = $this->openLead();
        Lead::query()->whereKey($current->getId())->update(['is_deleted' => 1]);

        $result = new SetLeadAiModeTool()
            ->withContext($other->app, $other->company, auth()->user())
            ->withTurn('thread', 'turn-1', 'Turn the AI off')
            ->__invoke(mode: 'off', lead_id: $other->getId());

        $this->assertSame('ok', $result['outcome'], json_encode($result));
    }

    public function testAFollowUpPlanIsRefusedOffTheCurrentLead(): void
    {
        $this->openLead();
        $other = $this->openLead();
        $plan = new ManualFollowUpPlan(
            channel: 'sms',
            body: 'Checking in',
            intervalMinutes: 60,
            maxAttempts: 2,
            startAt: now(),
            setAt: now(),
            setByUsersId: auth()->id(),
        );

        $refused = new SetLeadFollowUpPlanTool()
            ->withContext($other->app, $other->company, auth()->user())
            ->__invoke(channel: 'sms', prompt: 'Checking in', lead_id: $other->getId());
        $this->assertSame('not_current_lead', $refused['reason'], json_encode($refused));

        $this->expectException(InvalidArgumentException::class);
        new SetLeadFollowUpPlanAction($other, $plan, auth()->user())->execute();
    }

    /**
     * Creating the lead already gave the person a mode, so "has no mode yet" can no longer be what
     * decides whether a lead new to Kanvas says so.
     */
    public function testALeadPulledFromZohoStillAnnouncesItselfAsNew(): void
    {
        $aiTrigger = $this->watchWorkflowEvent(WorkflowEnum::TRIGGER_AI->value, Lead::class);
        $lead = $this->openLead();
        $activity = new class ($lead) extends ZohoPullLeadActivity {
            public function __construct(private Lead $lead)
            {
            }

            protected function syncLeadFromZoho(
                AppInterface $app,
                Companies $company,
                LeadReceiver $receiver,
                string $zohoLeadId
            ): ?Lead {
                return $this->lead;
            }
        };

        $activity->execute($lead, $this->kanvasApp, ['entity_id' => 'zoho-' . $lead->getId()]);

        $trigger = $this->firedWith($aiTrigger);
        $this->assertCount(1, $trigger);
        $this->assertSame(TriggersEnum::NEW_LEAD->value, $trigger->first()['trigger_type']);
    }

    public function testTheEnrollCommandNeedsTheDefaultsAndTheSettingAndWritesNothingOnADryRun(): void
    {
        $company = Companies::factory()->create();
        $person = PeopleFactory::new()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->id())
            ->create();
        $arguments = ['apps_id' => $this->kanvasApp->getId(), 'companies_id' => $company->getId()];

        $this->artisan('kanvas-guild:enroll-people-ai-state', $arguments)->assertFailed();

        $off = ['ai_mode' => IntelligenceModeEnum::IDLE->value, 'ai_follow_up' => false];
        $this->setting($company, PeopleAiStateService::CLOSED_DEFAULTS, $off);
        $this->setting($company, PeopleAiStateService::NO_LEAD_DEFAULTS, [...$off, 'ai_mode' => 'SUPPORT']);

        $this->artisan('kanvas-guild:enroll-people-ai-state', [...$arguments, '--dry-run' => true])
            ->assertSuccessful();
        $this->assertNull($this->service->stored($person));

        $this->setting($this->kanvasApp, PeopleAiStateService::FLAG, false);
        $this->artisan('kanvas-guild:enroll-people-ai-state', $arguments)->assertFailed();
        $this->artisan('kanvas-guild:enroll-people-ai-state', [...$arguments, '--dry-run' => true])
            ->assertSuccessful();
        $this->assertNull($this->service->stored($person), 'a state written with the setting off misses later choices');

        $this->setting($company, PeopleAiStateService::FLAG, true);
        $this->artisan('kanvas-guild:enroll-people-ai-state', $arguments)->assertSuccessful();
        $this->assertSame(IntelligenceModeEnum::SUPPORT, $this->service->stored($person)->aiMode);
    }

    public function testBothHistoryEventsAreKeptOutOfTheLedgerSweep(): void
    {
        $this->openLead();

        $this->assertTrue(
            Event::query()
                ->where('event_type', 'people.lead.changed')
                ->where('source_entity_id', $this->people->getId())
                ->exists()
        );
        $this->assertContains('people.lead.changed', config('nervous-system.ledger.preserve_event_types'));
        $this->assertContains('people.ai.state.changed', config('nervous-system.ledger.preserve_event_types'));
    }

    /**
     * @return Collection<int, string>
     */
    private function aiControlNotes(?Channel $channel): Collection
    {
        return $this->aiControlMessages($channel)
            ->map(fn (Message $note) => (string) data_get($note->message, 'content'));
    }

    /**
     * @return Collection<int, Message>
     */
    private function aiControlMessages(?Channel $channel): Collection
    {
        if ($channel === null) {
            return collect();
        }

        return $channel->messages()
            ->whereHas(
                'messageType',
                fn ($query) => $query->where('verb', LeadMessageTypeEnum::AI_CONTROL->value)
            )
            ->orderBy('messages.id')
            ->get();
    }

    private function update(?IntelligenceModeEnum $aiMode = null, ?bool $followUp = null): PeopleAiState
    {
        return new UpdatePeopleAiStateAction($this->people, $aiMode, $followUp, auth()->user())->execute();
    }

    /**
     * The test app signs every new user up as an admin, who may edit anyone.
     */
    private function userWithRole(string $role): Users
    {
        $user = $this->createUser();
        Bouncer::retract(RolesEnums::ADMIN->value)->from($user);
        Bouncer::assign($role)->to($user);
        Bouncer::refreshFor($user);

        return $user;
    }

    private function person(): People
    {
        return PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->withUserId(auth()->id())
            ->create();
    }

    private function openLead(array $attributes = []): Lead
    {
        return Lead::factory()
            ->withAppAndCompany($this->people->apps_id, $this->people->companies_id)
            ->create([
                'people_id' => $this->people->getId(),
                'leads_status_id' => $this->leadStatus(isOpen: true)->getId(),
                ...$attributes,
            ]);
    }

    private function close(Lead $lead): void
    {
        $lead->leads_status_id = $this->leadStatus(isOpen: false)->getId();
        $lead->saveOrFail();
    }

    private function leadStatus(bool $isOpen): LeadStatus
    {
        return LeadStatus::query()
            ->where('is_open', $isOpen)
            ->where('name', '!=', 'Duplicate')
            ->firstOrFail();
    }

    /**
     * Settings are mirrored in Redis, which no transaction rolls back. The restore is registered
     * once per owner and key: the callbacks run oldest first, so a second one would undo the first.
     */
    private function setting(Apps|Companies $owner, string $key, mixed $value): void
    {
        $restored = $owner::class . ':' . $owner->getId() . ':' . $key;

        if (! in_array($restored, $this->restoredSettings, true)) {
            $this->restoredSettings[] = $restored;
            $previous = $owner->get($key);
            $this->beforeApplicationDestroyed(
                fn () => $previous === null ? $owner->del($key) : $owner->set($key, $previous)
            );
        }

        $owner->set($key, $value);
    }
}
