<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use App\Console\Commands\Intelligence\Messaging\SendDelayMessageCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutOnChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Guild\Customers\Concerns\AssertsContactUsed;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;
use Tests\TestCase;

/**
 * The first reach-out files its message on the person's and the lead's history, never on the
 * conversation it leaves through. It is still the last place the person was written to.
 */
final class AgentReachOutRemembersConversationTest extends TestCase
{
    use AssertsContactUsed;
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social', 'intelligence'];

    public function testAReachOutIsRememberedOnTheConversationItLeftThrough(): void
    {
        $lead = $this->leadWithCellphone('+18095550170');
        $conversation = $this->conversationChannel($lead);
        $conversation->slug = 'twilio-8095550170';
        $conversation->saveOrFail();

        $outbound = $this->reachOut($lead, '+18095550170');

        $this->assertSame(
            DeliveryStatusEnum::ACCEPTED,
            Delivery::query()->where('message_id', $outbound->getId())->sole()->status,
            'the reach-out left'
        );
        $this->assertFalse(
            $conversation->messages()->whereKey($outbound->getId())->exists(),
            'and was filed on the histories alone'
        );

        foreach ([$lead->people, $lead] as $entity) {
            $this->assertContactUsed($entity, '+18095550170');
            $this->assertSame(
                $conversation->uuid,
                $entity->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value)
            );
            $this->assertNull(
                $entity->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value),
                'a message of ours never moves the medium'
            );
        }
    }

    public function testAReachOutOpensNoConversationToRemember(): void
    {
        $lead = $this->leadWithCellphone('+18095550171');

        $this->reachOut($lead, '+18095550171');

        $this->assertNull($lead->people->get(LeadConfigurationEnum::LAST_CONTACT_USED->value));
        $this->assertFalse(
            Channel::query()
                ->fromApp($this->currentApp())
                ->fromCompany($this->currentCompany())
                ->where('slug', 'twilio-8095550171')
                ->exists()
        );
    }

    public function testADelayedReachOutIsRememberedOnlyWhenItLeft(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection();
        $refused = $this->leadWithCellphone('+18095550172');
        $sent = $this->leadWithCellphone('+18095550173');

        $transport->sendResult = TransportResult::failed('30003', 'unreachable');
        $this->sendDelayed($refused, '8095550172');

        $transport->sendResult = null;
        $conversation = $this->sendDelayed($sent, '8095550173');

        $this->assertNull($refused->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertSame(
            $conversation->uuid,
            $sent->get(LeadConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value)
        );
    }

    private function sendDelayed(Lead $lead, string $number): Channel
    {
        $conversation = $this->conversationChannel($lead);
        $conversation->slug = 'twilio-' . $number;
        $conversation->saveOrFail();
        $message = $this->fileInConversation(
            $conversation,
            $lead,
            'fake-sms',
            ['content' => 'Hello', 'from_me' => true, 'chat_jid' => $number]
        );
        $message->set('communicationChannel', 'sms');

        $command = new SendDelayMessageCommand();
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));
        new ReflectionMethod(SendDelayMessageCommand::class, 'sendDelayedMessage')->invoke(
            $command,
            $lead,
            $message,
            'Hello'
        );

        return $conversation;
    }

    private function reachOut(Lead $lead, string $to): Message
    {
        $this->currentCompany()->set(
            IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value,
            auth()->user()->getId()
        );
        $agent = $this->agent();
        $this->useFakeProvider()->usesSmsSlug = true;
        $this->defaultSmsConnection(attributes: ['config' => ['agent_id' => $agent->getId()]]);

        return new AgentReachOutOnChannelAction(
            lead: $lead,
            agent: $agent,
            channelType: 'sms',
            recipient: $to,
        )->execute();
    }

    private function leadWithCellphone(string $number): Lead
    {
        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );

        $lead = Lead::factory()
            ->withAppAndCompany($this->currentApp()->getId(), $this->currentCompany()->getId())
            ->create();
        // Quietly: a saved contact opens its own conversation when the shared company has a sales agent.
        $lead->people->contacts()->createQuietly([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => Contact::cleanPhone($number),
            'weight' => 1,
        ]);

        return $lead;
    }

    private function agent(): Agent
    {
        $agentType = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create([
                'name' => 'Sales (Neuron Test)',
                'provider' => 'neuron',
                'handler' => SalesNeuronAgentStub::class,
            ]);

        return Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create([
                'name' => 'Sales',
                'agent_type_id' => $agentType->getId(),
                'soul' => 'Test',
                'instructions' => 'Always respond Hola Mundo',
                'output_format' => 'plain text',
            ]);
    }
}
