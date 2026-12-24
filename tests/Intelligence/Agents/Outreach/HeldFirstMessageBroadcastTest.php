<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use App\Console\Commands\Intelligence\Messaging\SendDelayMessageCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutOnChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Messages\Models\Message;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Stubs\Intelligence\SalesEmailEnvelopeNeuronAgentStub;
use Tests\TestCase;

final class HeldFirstMessageBroadcastTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'ecosystem'];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Event::fake([ChannelMessageCreatedEvent::class]);
    }

    public function testAFirstMessageThatWaitsIsNotAnnounced(): void
    {
        $held = $this->reachOut($this->lead(), deferDelivery: true);

        $this->assertTrue($held->isLocked());
        $this->assertFalse($held->isPublic());
        $this->assertNotEmpty($held->channels);
        Event::assertNotDispatched(ChannelMessageCreatedEvent::class);
    }

    public function testAnEmailHeldForApprovalIsNotAnnounced(): void
    {
        $lead = $this->lead();
        $lead->company->set(ConfigurationEnum::AGENT_AI_MODE->value, IntelligenceModeEnum::APPROVAL->value);

        try {
            $held = $this->reachOut($lead, deferDelivery: false);
        } finally {
            $lead->company->del(ConfigurationEnum::AGENT_AI_MODE->value);
        }

        $this->assertTrue($held->isLocked());
        $this->assertTrue($held->isPublic(), 'the reviewer finds the draft in their feed');
        Event::assertNotDispatched(ChannelMessageCreatedEvent::class);
    }

    public function testAFirstMessageSentAtOnceIsAnnounced(): void
    {
        $sent = $this->reachOut($this->lead(), deferDelivery: false);

        $this->assertFalse($sent->isLocked());
        Event::assertDispatched(
            ChannelMessageCreatedEvent::class,
            fn (ChannelMessageCreatedEvent $event): bool => $event->broadcastWith()['id'] === $sent->getId()
        );
    }

    public function testAHeldFirstMessageIsAnnouncedOnEveryChannelOnceItIsSent(): void
    {
        $lead = $this->lead();
        $held = $this->reachOut($lead, deferDelivery: true);

        $this->sendHeld($lead, $held);

        $this->assertTrue($held->refresh()->isBroadcastable());

        $announced = Event::dispatched(ChannelMessageCreatedEvent::class)
            ->map(fn (array $arguments): int => $arguments[0]->broadcastWith()['channel_id'])
            ->all();
        $this->assertEqualsCanonicalizing($held->channels->modelKeys(), $announced);
        $this->assertCount(2, $announced, 'the person\'s conversation and the lead\'s');
    }

    public function testAHeldFirstMessageWhoseSendWasRefusedIsNotAnnounced(): void
    {
        $lead = $this->lead();
        $held = $this->reachOut($lead, deferDelivery: true);
        $lead->people->contacts()->delete();

        $this->sendHeld($lead->fresh(), $held);

        $this->assertFalse($held->refresh()->isLocked(), 'the command does not pick it up again');
        Event::assertNotDispatched(ChannelMessageCreatedEvent::class);
    }

    private function sendHeld(Lead $lead, Message $held): void
    {
        $command = new SendDelayMessageCommand();
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));
        new ReflectionMethod($command, 'sendDelayedMessage')->invoke(
            $command,
            $lead,
            $held,
            $held->contentText()
        );
    }

    private function lead(): Lead
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $company->set(ConfigurationEnum::AI_AGENT_USER_ID->value, $user->getId());

        $lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create();
        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::EMAIL->value,
            'value' => 'prospect@kanvas.dev',
            'weight' => 1,
        ]);

        return $lead;
    }

    private function reachOut(Lead $lead, bool $deferDelivery): Message
    {
        $agentType = AgentType::factory()
            ->withAppId($lead->app->getId())
            ->create([
                'name' => 'Held First Message (Neuron Test)',
                'provider' => 'neuron',
                'handler' => SalesEmailEnvelopeNeuronAgentStub::class,
            ]);
        $agent = Agent::factory()
            ->withAppId($lead->app->getId())
            ->withCompanyId($lead->company->getId())
            ->create([
                'name' => 'Held First Message Agent',
                'agent_type_id' => $agentType->getId(),
                'soul' => 'Test',
                'instructions' => 'Return the structured email envelope',
                'output_format' => 'json',
            ]);

        return new AgentReachOutOnChannelAction(
            lead: $lead,
            agent: $agent,
            channelType: 'email',
            recipient: 'prospect@kanvas.dev',
            deferDelivery: $deferDelivery,
        )->execute();
    }
}
