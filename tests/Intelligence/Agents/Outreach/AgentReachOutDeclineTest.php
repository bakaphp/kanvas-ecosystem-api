<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Notifications\LeadNotification;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Enums\StatusEnum;
use Tests\Stubs\Intelligence\ScriptedNeuronAgentStub;
use Tests\Stubs\Intelligence\ScriptedNeuronProvider;
use Tests\TestCase;

/**
 * A first reach-out goes out only when the agent says to send it. What it writes instead, a refusal
 * or anything that is not a decision, stays on the lead for the people who work it.
 */
final class AgentReachOutDeclineTest extends TestCase
{
    use DatabaseTransactions;

    // An agent left with reach-out switched on would answer for every later test on this company.
    protected $connectionsToTransact = [null, 'intelligence'];

    private const string REFUSAL = 'I did not send a first reach-out SMS to Pat. '
        . 'They asked us to stop about the truck.';

    private int $lastMessageId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->lastMessageId = (int) Message::query()->max('id');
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

    /**
     * The first answer decides for the lead: with a message already filed, the next channel is asked
     * only what to write there, and a refusal is one more answer that is not a message.
     */
    public function testOnceAMessageIsFiledALaterChannelCannotDeclineForTheLead(): void
    {
        $lead = $this->leadWithPhoneAndEmail();
        ScriptedNeuronProvider::script([
            '{"send": true, "response": "Hi Pat! Want to bring the truck by?"}',
            '{"send": false, "reason": "They asked us not to write again.", "customer_asked_no_contact": true}',
        ]);

        $result = new AgentReachOutAction($lead, agent: $this->agent(), deferDelivery: true)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SCHEDULED, $result['status']);
        $this->assertSame(['sms'], $result['channels_scheduled']);
        $this->assertArrayNotHasKey('declined', $result);
        $this->assertCount(1, $this->reachOutMessages($lead), 'the text that was filed stays');
        $this->assertFalse(new LeadFollowUpEligibilityService()->aiFollowUpDisabled($lead->fresh()));

        $this->assertStringContainsString('"send": false', ScriptedNeuronProvider::$asked[0]);
        $this->assertStringNotContainsString(
            '"send": false',
            ScriptedNeuronProvider::$asked[1],
            'the second channel is not offered a decline'
        );
        $this->assertStringContainsString(
            'They asked us not to write again.',
            (string) $this->lastNote($lead)->message['content'],
            'what it answered in place of the email is kept'
        );
        Notification::assertNothingSentTo($lead->owner);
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
