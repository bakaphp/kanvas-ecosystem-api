<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Stores;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\AIAssistAgentResponderAction;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Sessions\Actions\PersistChatTurnToSocialAction;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Chat\Messages\Message as Turn;
use ReflectionClass;
use Tests\TestCase;
use Tests\Traits\MakesLeadConversations;
use Tests\Traits\MakesLeadStatuses;

/**
 * A customer-facing agent's history is the conversation with the customer. Real case: an AI Assist
 * draft a teammate never approved ("Want me to send this text to her?") sat in that history as the
 * agent's own reply, the customer texted "Yes" to something else, and the draft was sent to her.
 */
final class EntityRollupAudienceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesLeadConversations;
    use MakesLeadStatuses;

    private const string SMS = 'twilio-sms';
    private const string DRAFT = 'Here is a draft we can send her: Hi Jane, could you text a photo of the '
        . 'VIN? Want me to send this text to her, or would you like to make any changes?';

    protected $connectionsToTransact = [null, 'crm', 'social', 'workflow', 'intelligence'];

    public function testAnAiAssistAnswerIsNotPartOfTheCustomerConversation(): void
    {
        Queue::fake();
        $lead = $this->makeLead();

        $this->customerSays($lead, 'I want to stay at 500 a month');
        $this->onChannel(
            $this->channel($lead, ChannelNameEnum::AI_ASSIST->value),
            $this->agentSays($lead, self::DRAFT, $this->verbWrittenBy(AIAssistAgentResponderAction::class)),
        );
        $this->agentSays($lead, 'Hi Jane, are you still interested?');
        $this->customerSays($lead, 'Yes');

        $this->assertSame(
            [
                'user | I want to stay at 500 a month',
                'assistant | Hi Jane, are you still interested?',
                'user | Yes',
            ],
            $this->read($lead),
        );
        $this->assertContains('assistant | ' . self::DRAFT, $this->read($lead, includeInternal: true));
    }

    public function testTheAiAssistWriterFilesWithAVerbTheHistoryKnowsIsInternal(): void
    {
        $this->assertContains(
            $this->verbWrittenBy(AIAssistAgentResponderAction::class),
            EntityRollupMessageStore::INTERNAL_VERBS,
        );
    }

    public function testARowFiledUnderTheOldSpellingOfTheVerbIsStillInternal(): void
    {
        Queue::fake();
        $lead = $this->makeLead();

        $this->customerSays($lead, 'Do you have it in blue?');
        $this->agentSays($lead, self::DRAFT, 'ai_assist');

        $this->assertSame(['user | Do you have it in blue?'], $this->read($lead));
    }

    public function testARowOnAnInternalChannelIsLeftOutWhateverItsVerb(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $notes = $this->channel($lead, ChannelNameEnum::NOTES->value);

        $this->customerSays($lead, 'Do you have it in blue?');
        $this->onChannel($notes, $this->agentSays($lead, 'She will not qualify at that payment.', 'agent'));
        $this->onChannel($notes, $this->customerSays($lead, 'Tell her we only have red.', 'user'));

        $this->assertSame(['user | Do you have it in blue?'], $this->read($lead));
    }

    public function testABackendNoteAboutThePersonIsNotPartOfTheCustomerConversation(): void
    {
        Queue::fake();
        $lead = $this->makeLead();

        $this->customerSays($lead, 'Do you have it in blue?');
        new RecordPeopleNoteAction($lead->people)->execute('Opted out of text messages.', 'opt-out');
        new RecordPeopleNoteAction($lead->people)->recordAiControl('AI Off, Follow-Up On.');

        $this->assertSame(['user | Do you have it in blue?'], $this->read($lead));
        $this->assertCount(3, $this->read($lead, includeInternal: true));
    }

    public function testAnAiSettingsNoteFiledInThePersonsConversationIsNotReadBackToTheirAgent(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $conversation = new PeopleChannelService();

        $this->customerSays($lead, 'Do you have it in blue?');
        $onTheLead = new RecordLeadNoteAction($lead)->recordAiFollowUp(false);
        $onThePerson = new RecordPeopleNoteAction($lead->people)->recordAiModeSet('IDLE');
        $this->assertTrue($conversation->placeOnPersonChannel($onTheLead, $lead->people));
        $this->assertTrue($conversation->placeOnPersonChannel($onThePerson, $lead->people));

        $this->assertSame(['user | Do you have it in blue?'], $this->read($lead));
    }

    public function testAnActionFiledInThePersonsConversationStaysInTheCustomerConversation(): void
    {
        Queue::fake();
        $lead = $this->makeLead();

        $action = $this->customerSays($lead, 'Get Docs', 'get-docs');
        $lead->addToDefaultChannel($action);
        new PeopleChannelService()->placeOnPersonChannel($action, $lead->people);

        $this->assertSame(['user | Get Docs'], $this->read($lead));
    }

    public function testATeammatesChatWithAnInternalAgentIsNotACustomerConversation(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $chat = $this->verbWrittenBy(PersistChatTurnToSocialAction::class);
        $internal = ['agent_id' => $this->agent($lead, SystemUserAgent::class)->getId()];
        $customerFacing = ['agent_id' => $this->agent($lead, SalesAgent::class)->getId()];

        $this->customerSays($lead, 'Text Jane the trade link', $chat, $internal);
        $this->agentSays($lead, 'I have sent that text to Jane.', $chat, $internal);
        $this->customerSays($lead, 'Is the red one still there?', $chat, $customerFacing);
        $this->agentSays($lead, 'Yes, it is on the lot.', $chat, $customerFacing);

        $this->assertSame(AgentMessageTypeEnum::CHAT->value, $chat);
        $this->assertSame(
            ['user | Is the red one still there?', 'assistant | Yes, it is on the lot.'],
            $this->read($lead),
        );
    }

    public function testACustomersChatOutlivesItsAgentAndItsAgentType(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $chat = AgentMessageTypeEnum::CHAT->value;
        $assistant = $this->agent($lead, SalesAgent::class);
        $with = ['agent_id' => $assistant->getId()];

        $this->customerSays($lead, 'Is the red one still there?', $chat, $with);
        $this->agentSays($lead, 'Yes, it is on the lot.', $chat, $with);
        $assistant->type->delete();
        $assistant->delete();

        $this->assertSame(
            ['user | Is the red one still there?', 'assistant | Yes, it is on the lot.'],
            $this->read($lead),
        );
    }

    public function testASecondLeadWithOnlyInternalRowsDoesNotBringTheLabelBack(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $other = $this->secondLeadOf($lead);

        $this->customerSays($lead, 'Yes');
        $this->onChannel(
            $this->channel($other, ChannelNameEnum::AI_ASSIST->value),
            $this->agentSays($other, self::DRAFT, $this->verbWrittenBy(AIAssistAgentResponderAction::class)),
        );

        $this->assertSame(['user | Yes'], $this->read($lead));
    }

    public function testOneLeadNeedsNoLeadLabel(): void
    {
        Queue::fake();
        $lead = $this->makeLead();

        $this->customerSays($lead, 'Yes');
        $this->agentSays($lead, 'Friday is available.');

        foreach ([false, true] as $includeInternal) {
            $history = implode("\n", $this->read($lead, $includeInternal));

            $this->assertStringNotContainsString('[Lead:', $history);
        }
    }

    public function testWithSeveralLeadsACustomerFacingAgentsOwnTurnsCarryNoLabel(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $other = $this->secondLeadOf($lead);

        $this->customerSays($lead, 'Yes');
        $this->agentSays($lead, 'Friday is available.');
        $this->customerSays($other, 'And the truck?');

        $label = '[Lead: ' . $lead->title . '] ';

        $this->assertSame(
            [
                'user | ' . $label . 'Yes',
                'assistant | Friday is available.',
                'user | [Lead: Second deal (used)] And the truck?',
            ],
            $this->read($lead),
        );
        $this->assertContains(
            'assistant | ' . $label . 'Friday is available.',
            $this->read($lead, includeInternal: true),
        );
    }

    /**
     * Real case: a person said no on one lead, opened another a month later, and the agent asked to
     * write the new lead's first message read the old conversation as this one and refused.
     */
    public function testAnEarlierLeadIsMarkedEvenWhenTheLeadInScopeHasNoMessagesYet(): void
    {
        Queue::fake();
        $earlier = $this->makeLead();
        $earlier->forceFill(['leads_status_id' => self::lostLeadStatusId()])->saveOrFail();
        $inScope = $this->secondLeadOf($earlier);

        $this->customerSays($earlier, 'Not interested in selling it.');
        $this->agentSays($earlier, 'Understood.');

        $this->assertSame(
            [
                'user | [Lead: ' . $earlier->title . ' · earlier lead #' . $earlier->getId() . ', Lost] '
                    . 'Not interested in selling it.',
                'assistant | Understood.',
            ],
            $this->read($earlier, currentLead: $inScope),
        );
    }

    public function testWithALeadInScopeEveryMessageSaysWhichLeadItIsOn(): void
    {
        Queue::fake();
        $first = $this->makeLead();
        $first->forceFill(['leads_status_id' => self::lostLeadStatusId()])->saveOrFail();
        $inScope = $this->secondLeadOf($first);
        $later = $this->secondLeadOf($first);

        $this->customerSays($first, 'Not interested in selling it.');
        $this->customerSays($inScope, 'What would you give me for it now?');
        $this->customerSays($later, 'Also looking for a van.');

        $this->assertSame(
            [
                'user | [Lead: ' . $first->title . ' · earlier lead #' . $first->getId() . ', Lost] '
                    . 'Not interested in selling it.',
                'user | [Lead: Second deal (used) · this lead] What would you give me for it now?',
                'user | [Lead: Second deal (used) · later lead #' . $later->getId() . ', '
                    . $later->status()->first()->name . '] Also looking for a van.',
            ],
            $this->read($first, currentLead: $inScope),
        );
    }

    public function testAnInternalAssistantKeepsThePlainLeadLabel(): void
    {
        Queue::fake();
        $earlier = $this->makeLead();
        $inScope = $this->secondLeadOf($earlier);

        $this->customerSays($earlier, 'Not interested in selling it.');

        $this->assertSame(
            ['user | Not interested in selling it.'],
            $this->read($earlier, includeInternal: true, currentLead: $inScope),
            'one lead with messages is nothing to tell apart for a person on staff',
        );

        $this->customerSays($inScope, 'What would you give me for it now?');

        $this->assertSame(
            [
                'user | [Lead: ' . $earlier->title . '] Not interested in selling it.',
                'user | [Lead: Second deal (used)] What would you give me for it now?',
            ],
            $this->read($earlier, includeInternal: true, currentLead: $inScope),
        );
    }

    public function testTheLeadInScopeOnItsOwnNeedsNoLabel(): void
    {
        Queue::fake();
        $lead = $this->makeLead();

        $this->customerSays($lead, 'Yes');

        $this->assertSame(['user | Yes'], $this->read($lead, currentLead: $lead));
    }

    public function testAStoredReplyThatCarriesTheLabelIsReadWithoutIt(): void
    {
        Queue::fake();
        $lead = $this->makeLead();
        $label = '[Lead: ' . $lead->title . ']';

        $this->customerSays($lead, 'Yes');
        $this->agentSays($lead, $label . ' ' . $label . " Hi Jane.\n\n" . $label . ' <p>Sent.</p>');
        $this->agentSays($lead, $label . "\n");

        $this->assertSame(['user | Yes', "assistant | Hi Jane.\n\n<p>Sent.</p>"], $this->read($lead));
    }

    private function secondLeadOf(Lead $lead): Lead
    {
        return Lead::factory()
            ->withAppId($lead->apps_id)
            ->withCompanyId($lead->companies_id)
            ->withPeopleId($lead->people_id)
            ->create(['leads_status_id' => 1, 'title' => 'Second deal [used]']);
    }

    /**
     * @return list<string> "role | content" per turn, without the tag that says who a user turn is from
     */
    private function read(Lead $lead, bool $includeInternal = false, ?Lead $currentLead = null): array
    {
        $turns = new EntityRollupMessageStore(
            app: $lead->app,
            company: $lead->company,
            user: auth()->user(),
            entity: $lead->people,
            includeInternal: $includeInternal,
            currentLead: $currentLead,
        )->loadActive('thread');

        return array_map(
            fn (Turn $turn): string => $turn->getRole() . ' | ' . preg_replace(
                '/\[(Prospect|Owner|INTERNAL) - [^\]]*\] /',
                '',
                (string) $turn->getContent()
            ),
            $turns,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function customerSays(
        Lead $lead,
        string $content,
        string $verb = self::SMS,
        array $payload = []
    ): Message {
        return $this->onLeadAndPerson($lead, $this->leadMessage(
            $lead,
            $content,
            verb: $verb,
            payload: $payload
        ));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function agentSays(
        Lead $lead,
        string $content,
        string $verb = self::SMS,
        array $payload = []
    ): Message {
        return $this->onLeadAndPerson($lead, $this->leadMessage(
            $lead,
            $content,
            fromAgent: true,
            verb: $verb,
            payload: $payload
        ));
    }

    private function onLeadAndPerson(Lead $lead, Message $message): Message
    {
        $message->addEntity($lead->people);

        return $message;
    }

    private function onChannel(Channel $channel, Message $message): void
    {
        $channel->messages()->attach($message->getId(), ['users_id' => $message->users_id]);
    }

    private function channel(Lead $lead, string $name): Channel
    {
        return Channel::firstOrCreate(
            [
                'apps_id' => $lead->apps_id,
                'companies_id' => $lead->companies_id,
                'slug' => 'audience-' . $name . '-' . $lead->getId(),
            ],
            [
                'name' => $name,
                'description' => 't',
                'users_id' => auth()->user()->getId(),
                'entity_namespace' => Lead::class,
                'entity_id' => $lead->getId(),
            ]
        );
    }

    /**
     * @param class-string $handler
     */
    private function agent(Lead $lead, string $handler): Agent
    {
        $type = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => 'neuron', 'handler' => $handler]);

        return Agent::factory()
            ->withAppId($lead->apps_id)
            ->withCompanyId($lead->companies_id)
            ->create(['agent_type_id' => $type->getId()]);
    }

    /**
     * Read off the class, so a writer that goes back to a literal the history does not know fails here.
     *
     * @param class-string $writer
     */
    private function verbWrittenBy(string $writer): string
    {
        return (string) new ReflectionClass($writer)->getDefaultProperties()['messageTypeVerb'];
    }
}
