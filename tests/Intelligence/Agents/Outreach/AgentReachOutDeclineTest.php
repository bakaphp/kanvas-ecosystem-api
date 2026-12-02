<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use App\Console\Commands\Intelligence\Messaging\SendDelayMessageCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Notifications\LeadNotification;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Enums\StatusEnum;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Stubs\Intelligence\ScriptedNeuronAgentStub;
use Tests\Stubs\Intelligence\ScriptedNeuronProvider;
use Tests\TestCase;

/**
 * A first reach-out goes out only when the agent says to send it. What it writes instead, a refusal
 * or anything that is not a decision, stays on the lead for the people who work it.
 *
 * Serial: it sets the company's channel order and AI mode, which every process reads.
 */
#[Group('serial')]
final class AgentReachOutDeclineTest extends TestCase
{
    use DatabaseTransactions;

    // An agent left with reach-out switched on would answer for every later test on this company.
    protected $connectionsToTransact = [null, 'intelligence'];

    private const string REFUSAL = 'I did not send a first reach-out SMS to Pat. '
        . 'They asked us to stop about the truck.';

    private const array COMPANY_SETTINGS_TOUCHED = [
        CompanyConfigurationEnum::CHANNEL_ORDER->value,
        IntelligenceConfigurationEnum::AGENT_AI_MODE->value,
    ];

    private int $lastMessageId = 0;

    /** @var array<string, mixed> */
    private array $companySettingsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->lastMessageId = (int) Message::query()->max('id');

        $company = auth()->user()->getCurrentCompany();

        foreach (self::COMPANY_SETTINGS_TOUCHED as $key) {
            $this->companySettingsBefore[$key] = $company->get($key);
        }
    }

    /**
     * Company settings outlive the test transaction (Redis and the ecosystem connection), so each
     * goes back to what it was, not to nothing: a developer's own company may have one set.
     */
    protected function tearDown(): void
    {
        $company = auth()->user()->getCurrentCompany();

        foreach ($this->companySettingsBefore as $key => $value) {
            $value === null ? $company->del($key) : $company->set($key, $value);
        }

        parent::tearDown();
    }

    public function testADeclineSendsNothingOnAnyChannelAndLeavesTheReasonOnTheLead(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        $stage = $lead->pipeline_stage_id;
        ScriptedNeuronProvider::script(['{"send": false, "reason": "They already said no to this truck."}']);

        $result = new AgentReachOutAction($lead, agent: $this->agent())->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SKIPPED, $result['status']);
        $this->assertTrue($result['declined']);
        $this->assertFalse(AgentReachOutAction::reachedTheLead($result));
        $this->assertSame(StatusEnum::SKIPPED, AgentReachOutAction::workflowStatusOf($result));
        $this->assertCount(0, $this->reachOutMessages($lead));
        $this->assertCount(
            1,
            ScriptedNeuronProvider::$asked,
            'the second channel is not asked once the first declined'
        );

        $lead = $lead->fresh();
        $this->assertSame(
            AgentReachOutConfigEnum::STATUS_SKIPPED,
            (string) $lead->get(AgentReachOutConfigEnum::STATUS->value)
        );
        $this->assertStringContainsString(
            'They already said no to this truck.',
            (string) $lead->get(AgentReachOutConfigEnum::REASON->value)
        );
        $this->assertSame($stage, $lead->pipeline_stage_id, 'a lead nobody wrote to does not move a stage');

        $note = $this->lastNote($lead);
        $this->assertSame(0, (int) $note->is_public);
        $this->assertStringContainsString('They already said no to this truck.', (string) $note->message['content']);

        Notification::assertSentTo(
            $lead->owner,
            LeadNotification::class,
            fn (LeadNotification $notification): bool => str_contains(
                $notification->getEmailContent(),
                'They already said no to this truck.'
            )
        );
    }

    public function testFollowUpIsTurnedOffOnlyWhenTheCustomerAskedNotToBeContacted(): void
    {
        $eligibility = new LeadFollowUpEligibilityService();

        $lead = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script(['{"send": false, "reason": "No car in stock to offer."}']);
        $result = new AgentReachOutAction($lead, agent: $this->agent())->execute();

        $this->assertFalse($result['follow_up_turned_off']);
        $this->assertFalse($eligibility->aiFollowUpDisabled($lead->fresh()));

        $asked = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script([
            '{"send": false, "reason": "They asked us not to write again.", "customer_asked_no_contact": true}',
        ]);
        $result = new AgentReachOutAction($asked, agent: $this->agent())->execute();

        $this->assertTrue($result['follow_up_turned_off']);
        $this->assertTrue($eligibility->aiFollowUpDisabled($asked->fresh()));
    }

    public function testAnAnswerThatIsNotADecisionIsAskedForOnceMoreAndThenNotSent(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script([self::REFUSAL]);

        $result = new AgentReachOutAction($lead, agent: $this->agent())->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_FAILED, $result['status']);
        $this->assertSame(StatusEnum::FAILED, AgentReachOutAction::workflowStatusOf($result));
        $this->assertCount(0, $this->reachOutMessages($lead));
        $this->assertCount(4, ScriptedNeuronProvider::$asked, 'each channel is asked, then asked once more');
        $this->assertStringContainsString('JSON', ScriptedNeuronProvider::$asked[1]);
        $this->assertStringContainsString(
            'Send the first reach-out sms message',
            ScriptedNeuronProvider::$asked[1],
            'the second ask repeats the request: the first one is not in the history the agent reads'
        );
        $this->assertStringContainsString(self::REFUSAL, ScriptedNeuronProvider::$asked[1]);

        $lead = $lead->fresh();
        $this->assertSame(
            AgentReachOutConfigEnum::STATUS_FAILED,
            (string) $lead->get(AgentReachOutConfigEnum::STATUS->value)
        );
        $this->assertStringContainsString(self::REFUSAL, (string) $this->lastNote($lead)->message['content']);

        Notification::assertSentTo($lead->owner, LeadNotification::class);
    }

    public function testASecondAnswerThatIsADecisionIsSent(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script([
            'Hi Pat! Thanks for reaching out about the truck.',
            '{"send": true, "subject": "Your truck", "response": "Hi Pat! Thanks for reaching out about the truck."}',
        ]);

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: true)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SCHEDULED, $result['status']);
        $this->assertTrue(AgentReachOutAction::reachedTheLead($result));
        $this->assertNull(
            AgentReachOutAction::workflowStatusOf($result),
            'a reach-out that went out is an ordinary run'
        );

        $sent = $this->reachOutMessages($lead);
        $this->assertCount(2, $sent, 'one message per channel');

        foreach ($sent as $message) {
            $this->assertStringStartsWith(
                'Hi Pat! Thanks for reaching out about the truck.',
                (string) $message->message['content']
            );
        }

        Notification::assertNothingSentTo($lead->owner);
    }

    public function testADeclineOnALaterChannelWithdrawsTheDraftAnEarlierOneLeft(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script([
            '{"send": true, "response": "Hi Pat! Want to bring the truck by?"}',
            '{"send": false, "reason": "They asked us not to write again.", "customer_asked_no_contact": true}',
        ]);

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: true)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SKIPPED, $result['status']);
        $this->assertTrue($result['declined']);
        $this->assertTrue($result['follow_up_turned_off']);
        $this->assertFalse(AgentReachOutAction::reachedTheLead($result));
        $this->assertCount(0, $this->reachOutMessages($lead), 'the text held for later must not go out');
        $this->assertSame(StatusEnum::SKIPPED, AgentReachOutAction::workflowStatusOf($result));

        $withdrawn = Message::query()
            ->withoutGlobalScopes()
            ->where('id', '>', $this->lastMessageId)
            ->where('is_deleted', 1)
            ->pluck('id');
        $this->assertCount(1, $withdrawn);
        $this->assertFalse(
            Channel::query()->whereIn('last_message_id', $withdrawn)->exists(),
            'no conversation still shows the withdrawn draft as its last message'
        );
    }

    /**
     * The turn that declines takes its time, and the delayed send can deliver the held draft
     * meanwhile. What this run read when it filed the draft is then out of date.
     */
    public function testADraftDeliveredWhileTheNextChannelDeclinedIsNotTakenBack(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        $this->emailGoesFirst($lead);
        ScriptedNeuronProvider::script(
            [
                '{"send": true, "subject": "Your truck", "response": "Hi Pat! Want to bring the truck by?"}',
                '{"send": false, "reason": "They asked us not to write again.", "customer_asked_no_contact": true}',
            ],
            function (int $turn) use ($lead): void {
                if ($turn === 1) {
                    $this->delayedSendDelivers($lead, $this->reachOutMessages($lead)->sole());
                }
            }
        );

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: true)->execute();

        $delivered = $this->reachOutMessages($lead)->sole();
        $this->assertFalse($delivered->isLocked());
        $this->assertSame(AgentReachOutConfigEnum::STATUS_SENT, $result['status']);
        $this->assertSame(['email'], $result['channels_sent']);
        $this->assertSame([$delivered->getId()], $result['message_ids_sent']);
        $this->assertTrue($result['declined']);
        $this->assertTrue($result['follow_up_turned_off']);
        $this->assertNull(AgentReachOutAction::workflowStatusOf($result));
        Notification::assertSentOnDemandTimes(Blank::class, 1);
    }

    /**
     * The other order: the delayed send listed the draft, the decline took it back, and only then
     * does the delayed send get to it, with the copy it loaded while the draft was still held.
     */
    public function testAWithdrawnDraftIsNotSentByTheDelayedSendThatHadAlreadyLoadedIt(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        $this->emailGoesFirst($lead);
        $loadedByTheDelayedSend = null;
        ScriptedNeuronProvider::script(
            [
                '{"send": true, "subject": "Your truck", "response": "Hi Pat! Want to bring the truck by?"}',
                '{"send": false, "reason": "A person should call this customer first."}',
            ],
            function (int $turn) use ($lead, &$loadedByTheDelayedSend): void {
                if ($turn === 1) {
                    $loadedByTheDelayedSend = $this->reachOutMessages($lead)->sole();
                }
            }
        );

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: true)->execute();
        $this->delayedSendDelivers($lead, $loadedByTheDelayedSend);

        $this->assertTrue($result['declined']);
        $this->assertCount(0, $this->reachOutMessages($lead));
        Notification::assertSentOnDemandTimes(Blank::class, 0);
        $this->assertSame(
            AgentReachOutConfigEnum::STATUS_SKIPPED,
            (string) $lead->fresh()->get(AgentReachOutConfigEnum::STATUS->value),
            'a draft that was taken back does not turn the lead into one that was written to'
        );
    }

    public function testAnEmailHeldForApprovalIsWithdrawnWhenTheNextChannelDeclines(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        $this->emailGoesFirst($lead);
        $lead->company->set(IntelligenceConfigurationEnum::AGENT_AI_MODE->value, IntelligenceModeEnum::APPROVAL->value);
        ScriptedNeuronProvider::script([
            '{"send": true, "subject": "Your truck", "response": "Hi Pat! Want to bring the truck by?"}',
            '{"send": false, "reason": "A person should call this customer first."}',
        ]);

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: false)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SKIPPED, $result['status']);
        $this->assertTrue($result['declined']);
        $this->assertFalse($result['follow_up_turned_off']);
        $this->assertCount(0, $this->reachOutMessages($lead), 'the email waiting for approval must not be approved');
    }

    public function testAMessageThatAlreadyLeftStaysSentAndTheOwnerHearsOfTheDecline(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        $this->emailGoesFirst($lead);
        ScriptedNeuronProvider::script([
            '{"send": true, "subject": "Your truck", "response": "Hi Pat! Want to bring the truck by?"}',
            '{"send": false, "reason": "They asked us not to write again.", "customer_asked_no_contact": true}',
        ]);

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: false)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SENT, $result['status']);
        $this->assertSame(['email'], $result['channels_sent']);
        $this->assertTrue($result['declined']);
        $this->assertTrue($result['follow_up_turned_off']);
        $this->assertNull(AgentReachOutAction::workflowStatusOf($result), 'a message went out: an ordinary run');
        $this->assertCount(1, $this->reachOutMessages($lead));

        Notification::assertSentTo(
            $lead->owner,
            LeadNotification::class,
            fn (LeadNotification $notification): bool => str_contains(
                $notification->getEmailContent(),
                'had already gone out'
            )
        );
    }

    public function testTheAgentIsToldItsAnswerIsADecisionAndWhereTheMessageGoes(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script(['{"send": true, "subject": "Hello", "response": "Hi Pat."}']);

        new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: true)->execute();

        $this->assertCount(2, ScriptedNeuronProvider::$asked, 'one turn per channel, no second ask');
        $this->assertStringContainsString('"send": false', ScriptedNeuronProvider::$asked[0]);
        $this->assertStringContainsString('customer_asked_no_contact', ScriptedNeuronProvider::$asked[0]);
        $this->assertStringContainsString('This lead was opened ', ScriptedNeuronProvider::$asked[0]);
        $this->assertStringNotContainsString(
            'earlier lead',
            ScriptedNeuronProvider::$asked[0],
            'a person with one lead is told nothing about others'
        );
    }

    /**
     * @return Collection<int, Message>
     */
    private function reachOutMessages(Lead $lead): Collection
    {
        return Message::fromApp($lead->app)
            ->fromCompany($lead->company)
            ->where('id', '>', $this->lastMessageId)
            ->get()
            ->filter(fn (Message $message): bool => $message->hasTag(['agent-reach-out']))
            ->values();
    }

    private function lastNote(Lead $lead): Message
    {
        return Message::fromApp($lead->app)
            ->fromCompany($lead->company)
            ->where('id', '>', $this->lastMessageId)
            ->whereHas('messageType', fn ($query) => $query->where('verb', LeadMessageTypeEnum::NOTES->value))
            ->latest('id')
            ->firstOrFail();
    }

    /**
     * The step of the delayed-send command that sends one held draft, with the copy it was handed.
     */
    private function delayedSendDelivers(Lead $lead, Message $draft): void
    {
        $command = new SendDelayMessageCommand();
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        new ReflectionMethod(SendDelayMessageCommand::class, 'sendDelayedMessage')->invoke(
            $command,
            $lead,
            $draft,
            (string) $draft->message['content']
        );
    }

    private function emailGoesFirst(Lead $lead): void
    {
        $lead->company->set(CompanyConfigurationEnum::CHANNEL_ORDER->value, ['email', 'sms']);
    }

    private function leadWithPhoneAndEmail(): Lead
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $company->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, $user->getId());

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );

        $lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create(['leads_owner_id' => $user->getId()]);

        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => '+15551234567',
            'weight' => 1,
        ]);
        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::EMAIL->value,
            'value' => 'pat@example.com',
            'weight' => 1,
        ]);

        return $lead;
    }

    private function agent(): Agent
    {
        $app = app(Apps::class);

        $agentType = AgentType::factory()
            ->withAppId($app->getId())
            ->create([
                'name' => 'Sales (scripted)',
                'provider' => 'neuron',
                'handler' => ScriptedNeuronAgentStub::class,
            ]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create([
                'name' => 'Reach-out scripted',
                'agent_type_id' => $agentType->getId(),
                'soul' => 'Test',
                'instructions' => 'Test',
                'output_format' => 'json',
            ]);
    }
}
