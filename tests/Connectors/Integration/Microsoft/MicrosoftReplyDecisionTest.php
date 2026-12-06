<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Microsoft;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Microsoft\Actions\MicrosoftAgentChannelResponderAction;
use Kanvas\Intelligence\Agents\Exceptions\AgentMessageNotSentException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Stubs\Intelligence\ScriptedCustomerFacingAgentStub;
use Tests\Stubs\Intelligence\ScriptedNeuronProvider;
use Tests\TestCase;

/**
 * An Outlook reply from a customer-facing agent is a decision like every other channel's: a decline
 * never reaches Microsoft Graph.
 */
final class MicrosoftReplyDecisionTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentCompany()->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());
    }

    protected function tearDown(): void
    {
        $this->currentCompany()->del(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value);

        parent::tearDown();
    }

    public function testADeclinedReplyIsNeverEmailed(): void
    {
        Http::fake();
        [$channel, $inbound] = $this->outlookEmail();
        ScriptedNeuronProvider::script(['{"send": false, "reason": "Pat confirms pricing first."}']);

        try {
            new MicrosoftAgentChannelResponderAction($channel, $inbound, $this->agent())->execute();
            $this->fail('A declined reply must not be filed or sent.');
        } catch (AgentMessageNotSentException $notSent) {
            $this->assertSame(AgentMessageNotSentException::DECLINED, $notSent->reason);
        }

        Http::assertNothingSent();
        $this->assertStringContainsString('"send": false', ScriptedNeuronProvider::$asked[0]);
    }

    /**
     * @return array{Channel, Message}
     */
    private function outlookEmail(): array
    {
        $lead = $this->leadOf($this->personWithCellphone('+18095550790'));
        $channel = $this->conversationChannel($lead, 'microsoft-');
        $inbound = $this->fileInConversation(
            $channel,
            $lead,
            'microsoft-email',
            [
                'content' => 'Can you send me the pricing sheet?',
                'from_me' => false,
                'from_email' => 'alex@vendor.test',
                'subject' => 'Pricing',
                'message_id' => '--',
            ]
        );

        return [$channel, $inbound->fresh()];
    }

    private function agent(): Agent
    {
        $agentType = AgentType::factory()
            ->withAppId($this->currentApp()->getId())
            ->create([
                'name' => 'Sales (scripted)',
                'provider' => 'neuron',
                'handler' => ScriptedCustomerFacingAgentStub::class,
            ]);

        return Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create([
                'name' => 'Sofia',
                'agent_type_id' => $agentType->getId(),
                'instructions' => 'Test',
                'output_format' => 'json',
            ]);
    }
}
