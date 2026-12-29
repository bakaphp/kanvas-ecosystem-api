<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\KanvasGenericNeuronAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendSmsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\CancelLeadFollowUpPlanTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpEnabledTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp\SetLeadFollowUpPlanTool;
use Kanvas\Intelligence\Enums\AgentEnum;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\Users\Models\Users;
use Tests\Stubs\FollowUp\FollowUpAgentStub;
use Tests\TestCase;

final class LeadOutsideConversationConfirmationTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social'];

    private const string BODY = 'The Land Cruiser is still here. Ask when they can come in.';

    private string $threadId;
    private mixed $previousAiAgentUserId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->threadId = (string) Str::uuid();
        $this->previousAiAgentUserId = $this->company()->get(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value);
        $this->company()->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, $this->user()->getId());
        $this->seedAgent(AgentEnum::FOLLOW_UP_ENGAGER->value, FollowUpAgentStub::class);
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis too, which the transaction does not roll back.
        $key = IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value;
        $this->previousAiAgentUserId === null
            ? $this->company()->del($key)
            : $this->company()->set($key, $this->previousAiAgentUserId);

        parent::tearDown();
    }

    public function testAPlanOnAnotherCustomersLeadWaitsForThePerson(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();

        $result = $this->planTool($conversationLead->people, 'turn-1')->__invoke(
            lead_id: $otherLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
        );

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
        $this->assertFalse($result['executed']);
        $this->assertSame($otherLead->getId(), $result['lead_id']);
        $this->assertSame($otherLead->people->getName(), $result['lead_customer']);
        $this->assertSame($conversationLead->people->getName(), $result['conversation_customer']);
        $this->assertNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testTheSameTurnCannotConfirmItself(): void
    {
        $otherLead = $this->seedLead();
        $tool = $this->planTool($this->seedLead(), 'turn-1');

        $preview = $tool->__invoke(lead_id: $otherLead->getId(), channel: 'sms', prompt: self::BODY);
        $result = $tool->__invoke(
            lead_id: $otherLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
            confirmation_token: $preview['confirmation_token'],
        );

        $this->assertSame('denied', $result['outcome'], json_encode($result));
        $this->assertNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testThePersonsYesOnALaterTurnSetsThePlan(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();

        $preview = $this->planTool($conversationLead, 'turn-1')->__invoke(
            lead_id: $otherLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
        );
        $result = $this->planTool($conversationLead, 'turn-2')->__invoke(
            lead_id: $otherLead->getId(),
            channel: 'sms',
            prompt: self::BODY . ' Offer a test drive.',
            confirmation_token: $preview['confirmation_token'],
        );

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertNotNull($otherLead->refresh()->getFollowUpPlan());
        $this->assertNull($conversationLead->refresh()->getFollowUpPlan());
    }

    public function testAYesConfirmsWithoutTheTokenTheAgentNoLongerHolds(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $ask = fn (string $turnId, string $said): array => $this->planTool($conversationLead, $turnId, $said)
            ->__invoke(lead_id: $otherLead->getId(), channel: 'sms', prompt: self::BODY);

        $this->assertSame('confirmation_required', $ask('turn-1', 'Follow up with the other one')['status']);
        $this->assertSame('denied', $ask('turn-1', 'Follow up with the other one')['outcome']);
        $this->assertSame('denied', $ask('turn-2', 'Which vehicle was it?')['outcome']);
        $this->assertNull($otherLead->refresh()->getFollowUpPlan());

        $this->assertSame('ok', $ask('turn-3', 'yes')['outcome']);
        $this->assertNotNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testAYesDoesNotCoverTheLeadOnceItIsAnotherCustomers(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $ask = fn (string $turnId, string $said): array => $this->planTool($conversationLead, $turnId, $said)
            ->__invoke(lead_id: $otherLead->getId(), channel: 'sms', prompt: self::BODY);

        $ask('turn-1', 'Follow up with the other one');
        Lead::query()->whereKey($otherLead->getId())->update(['people_id' => $this->seedLead()->people_id]);

        $this->assertSame('confirmation_required', $ask('turn-2', 'yes')['status']);
        $this->assertNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testAYesWithTheTokenOfAnotherLeadIsAskedAgain(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $thirdLead = $this->seedLead();
        $ask = fn (Lead $lead, string $turnId, string $said, ?string $token = null): array => $this
            ->planTool($conversationLead, $turnId, $said)
            ->__invoke(
                lead_id: $lead->getId(),
                channel: 'sms',
                prompt: self::BODY,
                confirmation_token: $token,
            );

        $ask($otherLead, 'turn-1', 'Follow up with both');
        $third = $ask($thirdLead, 'turn-1', 'Follow up with both');
        $result = $ask(
            $otherLead,
            'turn-2',
            'yes',
            $third['confirmation_token']
        );

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
        $this->assertNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testANoCancelsTheRequest(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $ask = fn (string $turnId, string $said): array => $this->planTool($conversationLead, $turnId, $said)
            ->__invoke(lead_id: $otherLead->getId(), channel: 'sms', prompt: self::BODY);

        $ask('turn-1', 'Follow up with the other one');

        $this->assertSame('denied', $ask('turn-2', 'no')['outcome']);
        $this->assertSame('confirmation_required', $ask('turn-3', 'yes')['status']);
        $this->assertNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testATextThatCannotBeSentIsNotAskedAbout(): void
    {
        $otherLead = $this->seedLead();
        $otherLead->set('do_not_contact', true);

        $result = $this->wire(new SendSmsTool(), $this->seedLead(), 'turn-1')
            ->__invoke(lead_id: $otherLead->getId(), message: 'Still interested?');

        $this->assertSame('error', $result['status'], json_encode($result));
        $this->assertArrayNotHasKey('confirmation_token', $result);
    }

    public function testAConversationLeadWithNoPersonStillAsksAboutAnotherLead(): void
    {
        $conversationLead = $this->seedLead();
        $conversationLead->people_id = 0;
        $conversationLead->unsetRelation('people');

        $result = $this->planTool($conversationLead, 'turn-1')
            ->__invoke(lead_id: $this->seedLead()->getId(), channel: 'sms', prompt: self::BODY);

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
    }

    public function testAPlanThatWouldBeTurnedDownAnywayIsNotAskedAbout(): void
    {
        $otherLead = $this->seedLead();

        $result = $this->planTool($this->seedLead(), 'turn-1')->__invoke(
            lead_id: $otherLead->getId(),
            channel: 'fax',
            prompt: self::BODY,
        );

        $this->assertArrayNotHasKey('confirmation_token', $result, json_encode($result));
    }

    public function testATokenForOneLeadDoesNotOpenAnother(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $thirdLead = $this->seedLead();

        $preview = $this->planTool($conversationLead, 'turn-1')->__invoke(
            lead_id: $otherLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
        );
        $result = $this->planTool($conversationLead, 'turn-2')->__invoke(
            lead_id: $thirdLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
            confirmation_token: $preview['confirmation_token'],
        );

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
        $this->assertNull($thirdLead->refresh()->getFollowUpPlan());
    }

    public function testTheConversationsOwnLeadAndAnotherLeadOfTheSamePersonAreNotAskedAbout(): void
    {
        $conversationLead = $this->seedLead();
        $sameCustomerLead = $this->seedLead(peopleId: (int) $conversationLead->people_id);

        $own = $this->planTool($conversationLead, 'turn-1')->__invoke(
            lead_id: $conversationLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
        );
        $sibling = $this->planTool($conversationLead->people, 'turn-1')->__invoke(
            lead_id: $sameCustomerLead->getId(),
            channel: 'sms',
            prompt: self::BODY,
        );

        $this->assertSame('ok', $own['outcome'], json_encode($own));
        $this->assertSame('ok', $sibling['outcome'], json_encode($sibling));
    }

    public function testAToolWithNoConversationRecordActsAsBefore(): void
    {
        $lead = $this->seedLead();

        $result = $this->planTool(null, 'turn-1')->__invoke(lead_id: $lead->getId(), channel: 'sms', prompt: self::BODY);

        $this->assertSame('ok', $result['outcome'], json_encode($result));
    }

    public function testCancelAndTheSwitchWaitToo(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $this->planTool(null, 'turn-0')->__invoke(lead_id: $otherLead->getId(), channel: 'sms', prompt: self::BODY);

        $cancel = $this->wire(new CancelLeadFollowUpPlanTool(), $conversationLead, 'turn-1')
            ->__invoke(lead_id: $otherLead->getId());
        $switch = $this->wire(new SetLeadFollowUpEnabledTool(), $conversationLead, 'turn-1')
            ->__invoke(lead_id: $otherLead->getId(), enabled: false);

        $this->assertSame('confirmation_required', $cancel['status'], json_encode($cancel));
        $this->assertSame('confirmation_required', $switch['status'], json_encode($switch));
        $this->assertNotNull($otherLead->refresh()->getFollowUpPlan());
    }

    public function testAYesToSwitchingFollowUpOffDoesNotSwitchItOn(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();

        $preview = $this->wire(new SetLeadFollowUpEnabledTool(), $conversationLead, 'turn-1')
            ->__invoke(lead_id: $otherLead->getId(), enabled: false);
        $result = $this->wire(new SetLeadFollowUpEnabledTool(), $conversationLead, 'turn-2')->__invoke(
            lead_id: $otherLead->getId(),
            enabled: true,
            confirmation_token: $preview['confirmation_token'],
        );

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
    }

    public function testATextToAnotherCustomerIsNotSentBeforeThePersonAgrees(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $sent = 0;
        $tool = new SendSmsTool(function () use (&$sent): array {
            $sent++;

            return [];
        });

        $result = $this->wire($tool, $conversationLead, 'turn-1')
            ->__invoke(lead_id: $otherLead->getId(), message: 'Still interested?');

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
        $this->assertSame(0, $sent);
    }

    public function testACustomerFacingAgentIsRefusedOutrightAndOfferedNoToken(): void
    {
        $conversationLead = $this->seedLead();
        $otherLead = $this->seedLead();
        $sent = 0;
        $tool = new SendSmsTool(function () use (&$sent): array {
            $sent++;

            return [];
        });
        $tool->withContext(
            app(Apps::class),
            $this->company(),
            $this->user(),
            $this->seedAgent('Sally', SalesAgent::class),
        )->withTurn($this->threadId, 'turn-1')->withConversationRecord($conversationLead);

        $result = $tool->__invoke(lead_id: $otherLead->getId(), message: 'Still interested?');

        $this->assertSame('denied', $result['outcome'], json_encode($result));
        $this->assertArrayNotHasKey('confirmation_token', $result);
        $this->assertArrayNotHasKey('lead_customer', $result);
        $this->assertSame(0, $sent);
    }

    public function testTheAgentHandsItsToolsTheRecordTheConversationIsOn(): void
    {
        $lead = $this->seedLead();
        $otherLead = $this->seedLead();
        $handler = new class () extends KanvasGenericNeuronAgent {
            public function wired(object $tool): object
            {
                return $this->mergeRegisteredTools([$tool], null, CapabilityFrameworkEnum::NEURON)[0];
            }
        };
        $handler->setConfiguration(
            $this->seedAgent('Polly', KanvasGenericNeuronAgent::class),
            $lead->people,
            $this->user(),
        );
        $handler->setThreadId($this->threadId);
        $handler->setCurrentLead($lead);

        $this->assertTrue($handler->conversationRecord()->is($lead));

        $result = $handler->wired(new SendSmsTool(fn (): array => $this->fail('The text was sent.')))
            ->withTurn($this->threadId, 'turn-1')
            ->__invoke(lead_id: $otherLead->getId(), message: 'Still interested?');

        $this->assertSame('confirmation_required', $result['status'], json_encode($result));
    }

    private function planTool(
        Lead|People|null $conversationRecord,
        string $turnId,
        ?string $said = null
    ): SetLeadFollowUpPlanTool {
        return $this->wire(
            new SetLeadFollowUpPlanTool(),
            $conversationRecord,
            $turnId,
            $said,
        );
    }

    /**
     * @template T of object
     * @param T $tool
     * @return T
     */
    private function wire(
        object $tool,
        Lead|People|null $conversationRecord,
        string $turnId,
        ?string $said = null
    ): object {
        return $tool
            ->withContext(app(Apps::class), $this->company(), $this->user())
            ->withTurn($this->threadId, $turnId, $said)
            ->withConversationRecord($conversationRecord);
    }

    private function user(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->user()->getCurrentCompany();
    }

    private function seedLead(?int $peopleId = null): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create([
                'leads_owner_id' => $this->user()->getId(),
                ...($peopleId !== null ? ['people_id' => $peopleId] : []),
            ]);
    }

    private function seedAgent(string $name, string $handler): Agent
    {
        $agentType = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => 'neuron', 'handler' => $handler]);

        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create([
                'name' => $name,
                'agent_type_id' => $agentType->getId(),
                'user_id' => $this->user()->getId(),
                'is_active' => true,
                'role' => ['background' => [], 'steps' => [], 'output' => ''],
            ]);
    }
}
