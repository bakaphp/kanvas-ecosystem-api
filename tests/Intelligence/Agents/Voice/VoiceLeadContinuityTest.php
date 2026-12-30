<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Intelligence\Mutations\VoiceAgentCallerMutation;
use Bouncer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Support\Setup;
use Kanvas\Intelligence\Agents\Actions\Voice\BuildVoiceAgentLeadContextAction;
use Kanvas\Intelligence\Agents\Actions\Voice\CaptureVoiceCallerAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\Services\ContactHistoryService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;
use Tests\Traits\CreatesBareApps;

final class VoiceLeadContinuityTest extends TestCase
{
    use CreatesBareApps;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence'];

    public function testCallSummaryIsReadBackOnTheNextContact(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();

        $result = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            interest: '2021 Civic',
            direction: 'inbound',
            summary: '[voice inbound 2026-11-03 14:15 UTC, conversation] Wants the price by text.',
        )->execute();

        $this->assertSame('success', $result['status']);
        $this->assertNull($result['lead_id']);

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertNotNull($context);
        $this->assertStringContainsString('Wants the price by text.', $context['summary']);
        $this->assertStringContainsString('Interest: 2021 Civic', $context['context_info']);
    }

    public function testCaptureWithoutSummaryAddsNoHistory(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();

        new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            name: 'Ana Perez',
            direction: 'inbound',
        )->execute();

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertNotNull($context);
        $this->assertNull($context['context_info']);
    }

    public function testANumberCapturedInOneFormatIsRecognizedInAnother(): void
    {
        $agent = $this->createAgent();
        $local = (string) random_int(1000000, 9999999);

        new CaptureVoiceCallerAction(agent: $agent, phone: '+1809' . $local, direction: 'inbound')->execute();

        $formatted = '+1 (809) ' . substr($local, 0, 3) . '-' . substr($local, 3);
        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $formatted)->execute();

        $this->assertNotNull($context);
        $this->assertTrue($context['is_returning']);
    }

    public function testACaptureUnderAnotherAppsKeyLandsOnTheAgentsApp(): void
    {
        $agent = $this->createAgent();
        $agentApp = app(Apps::class);
        $runtimeApp = $this->createBareApp();
        app()->scoped(Apps::class, fn () => $runtimeApp);
        Bouncer::scope()->to(RolesEnums::getScope($runtimeApp));

        try {
            $result = new CaptureVoiceCallerAction(
                agent: $agent,
                phone: $this->uniquePhone(),
                interest: '2021 Civic',
                direction: 'inbound',
                wantsAppointment: true,
            )->execute();
        } finally {
            app()->scoped(Apps::class, fn () => $agentApp);
            Bouncer::scope()->to(RolesEnums::getScope($agentApp));
        }

        $this->assertSame('success', $result['status']);
        $this->assertSame($agent->apps_id, People::find($result['people_id'])->apps_id);
        $this->assertSame($agent->apps_id, Lead::find($result['lead_id'])->apps_id);
    }

    public function testTheMutationBindsTheAgentsAppForACrossAppRuntimeKey(): void
    {
        config(['kanvas.voice_runtime.cross_app' => true]);
        $agent = $this->createAgent();
        $agentApp = app(Apps::class);
        $runtimeApp = $this->createBareApp();
        app()->scoped(Apps::class, fn () => $runtimeApp);

        try {
            $result = new VoiceAgentCallerMutation()->capture(null, [
                'agent_uuid' => $agent->uuid,
                'phone' => $this->uniquePhone(),
                'direction' => 'inbound',
            ]);
            $boundApp = app(Apps::class)->getId();
        } finally {
            app()->scoped(Apps::class, fn () => $agentApp);
            Bouncer::scope()->to(RolesEnums::getScope($agentApp));
        }

        $this->assertSame('success', $result['status']);
        $this->assertSame($agent->apps_id, $boundApp);
    }

    public function testAWithheldCallerIdMatchesNobody(): void
    {
        $agent = $this->createAgent();
        new CaptureVoiceCallerAction(agent: $agent, phone: $this->uniquePhone(), direction: 'inbound')
            ->execute();

        $this->assertNull(VoiceCallerLookupService::find($agent->app, $agent->company, ''));
        $this->assertNull(VoiceCallerLookupService::find($agent->app, $agent->company, 'anonymous'));
    }

    public function testABlankNameKeepsThePlaceholder(): void
    {
        $phone = $this->uniquePhone();

        $result = new CaptureVoiceCallerAction(
            agent: $this->createAgent(),
            phone: $phone,
            name: '   ',
            direction: 'inbound',
        )->execute();

        $this->assertSame($phone, People::find($result['people_id'])->firstname);
    }

    public function testANameSaidOnTheCallReplacesUnknown(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->captureName($agent, $phone, null);
        $people->forceFill(['firstname' => 'Unknown', 'lastname' => '', 'name' => 'Unknown'])->saveOrFail();

        $people = $this->captureName($agent, $phone, 'Rafael Lopez');

        $this->assertSame('Rafael', $people->firstname);
        $this->assertSame('Lopez', $people->lastname);
        $this->assertSame('Rafael Lopez', $people->name);
    }

    public function testTheFirstNameGivenReplacesThePhoneInTheFullName(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $this->captureName($agent, $phone, null);

        // Trimmed: opening the lead re-saves the person through UpdatePeopleAction, which
        // joins first and last name with a space even when there is no last name.
        $this->assertSame('Rafael', trim($this->captureName($agent, $phone, 'Rafael')->name));
    }

    public function testARealNameIsNeverOverwritten(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $this->captureName($agent, $phone, 'Maria');

        $people = $this->captureName($agent, $phone, 'Eduardo');

        $this->assertSame('Maria', $people->firstname);
        $this->assertSame('Maria', trim($people->name));
    }

    public function testPlaceholderNames(): void
    {
        foreach (['', '  ', '+1 (809) 555-0101', 'Unknown', 'unknown guest', 'UNKNOWN CALLER'] as $name) {
            $this->assertTrue(VoiceCallerLookupService::isPlaceholderName($name), $name);
        }
        foreach (['Rafael', 'Unknown Pleasures', 'Unknownson'] as $name) {
            $this->assertFalse(VoiceCallerLookupService::isPlaceholderName($name), $name);
        }
    }

    public function testAContactWithOnlyAFullNameIsKnownByIt(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->captureName($agent, $phone, null);
        // A connector import fills `name` and leaves the firstname/lastname parts empty.
        $people->updateQuietly(['firstname' => '', 'lastname' => '', 'name' => 'Rafael Lopez']);

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertSame('Rafael Lopez', $context['name']);
        $this->assertSame('Rafael Lopez', VoiceCallerLookupService::knownName($people));
    }

    public function testAskingForAnAppointmentOnAnOutboundCallCreatesALead(): void
    {
        $result = new CaptureVoiceCallerAction(
            agent: $this->createAgent(),
            phone: $this->uniquePhone(),
            direction: 'outbound',
            wantsAppointment: true,
            appointmentPreference: 'Tomorrow at 3 PM',
        )->execute();

        $this->assertSame('success', $result['status']);
        $this->assertTrue($result['created_lead']);
        $this->assertNotNull($result['lead_id']);
    }

    public function testAnOutboundCallWithoutIntentCreatesNoLead(): void
    {
        $result = new CaptureVoiceCallerAction(
            agent: $this->createAgent(),
            phone: $this->uniquePhone(),
            direction: 'outbound',
        )->execute();

        $this->assertSame('success', $result['status']);
        $this->assertNull($result['lead_id']);
    }

    public function testRecentTextMessagesAreIncludedNewestOnly(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();

        $result = new CaptureVoiceCallerAction(agent: $agent, phone: $phone, direction: 'inbound')->execute();
        $people = People::find($result['people_id']);
        $smsThread = $this->smsThread($agent, $people);

        for ($i = 1; $i <= 8; $i++) {
            $this->attachTextMessage($people, "Text {$i}", fromAgent: $i % 2 === 0, channel: $smsThread);
        }

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertNotNull($context['recent_messages']);
        $this->assertStringStartsWith('Recent messages:', $context['recent_messages']);
        $this->assertStringContainsString('[Agent] Text 8', $context['recent_messages']);
        $this->assertStringNotContainsString('Text 1', $context['recent_messages']);
        $this->assertStringContainsString('[Agent] Text 8', $context['summary']);
    }

    public function testHistoryStaysOnThePersonAfterALeadIsOpened(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $first = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            direction: 'inbound',
            summary: '[voice inbound 2026-11-02 10:00 UTC, conversation] Asked about the Civic.',
        )->execute();
        $second = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            direction: 'inbound',
            summary: '[voice inbound 2026-11-03 10:00 UTC, conversation] Booked a test drive.',
            wantsAppointment: true,
        )->execute();

        $this->assertNull($first['lead_id']);
        $this->assertNotNull($second['lead_id']);
        $people = People::find($second['people_id']);
        $personHistory = new ContactHistoryService()->forPeople($people);
        $this->assertCount(2, $personHistory);
        $this->assertSame([], Lead::find($second['lead_id'])->get(ConfigurationEnum::LEAD_CONTACT_HISTORY->value) ?? []);

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertSame($second['lead_id'], $context['lead_id']);
        $this->assertStringContainsString('Asked about the Civic.', $context['context_info']);
        $this->assertStringContainsString('Booked a test drive.', $context['context_info']);
    }

    public function testAnExplicitPersonWinsOnASharedNumber(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        // The lookup by number alone prefers whoever has a lead.
        $withLead = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            direction: 'inbound',
            wantsAppointment: true,
        )->execute();
        $dialed = $this->personSharing($agent, $phone, 'Dialed');

        $capture = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            direction: 'outbound',
            summary: '[voice outbound 2026-11-04 15:00 UTC, conversation] Will pay on Friday.',
            peopleId: $dialed->getId(),
        )->execute();
        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone, peopleId: $dialed->getId())->execute();

        $this->assertSame($dialed->getId(), $capture['people_id']);
        $this->assertNull($capture['lead_id']);
        $this->assertNull($context['lead_id']);
        $this->assertStringContainsString('Will pay on Friday.', $context['context_info']);
        $this->assertSame([], new ContactHistoryService()->forPeople(People::find($withLead['people_id'])));
    }

    public function testAPeopleIdWithoutTheNumberIsIgnored(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $caller = new CaptureVoiceCallerAction(agent: $agent, phone: $phone, direction: 'inbound')->execute();
        $someoneElse = new CaptureVoiceCallerAction(agent: $agent, phone: $this->uniquePhone(), direction: 'inbound')
            ->execute();

        $resolved = VoiceCallerLookupService::resolve(
            $agent->app,
            $agent->company,
            $phone,
            $someoneElse['people_id']
        );

        $this->assertSame($caller['people_id'], $resolved?->getId());
    }

    public function testAContactWithoutALeadIsNotDescribedAsOne(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $this->captureName($agent, $phone, 'Ana Perez');

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertNull($context['lead_id']);
        $this->assertStringContainsString('We already know this contact: Ana Perez.', $context['summary']);
        $this->assertStringNotContainsStringIgnoringCase('lead', $context['summary']);
    }

    public function testAnotherAgentsCallsAreNotInTheContext(): void
    {
        $sales = $this->createAgent();
        $pm = $this->createAgent();
        $phone = $this->uniquePhone();
        $this->captureSummary($sales, $phone, 'Wants the Nano Pro demo.');

        $context = new BuildVoiceAgentLeadContextAction(agent: $pm, phone: $phone)->execute();

        $this->assertNotNull($context);
        $this->assertNull($context['context_info']);
        $this->assertStringNotContainsString('Nano Pro', $context['summary']);
    }

    public function testASharedAgentsCallsAreInTheContext(): void
    {
        $sales = $this->createAgent();
        $followUp = $this->createAgent();
        $followUp->update(['config' => [Agent::SHARED_THREADS_CONFIG_KEY => [$sales->getId()]]]);
        $phone = $this->uniquePhone();
        $this->captureSummary($sales, $phone, 'Wants the Nano Pro demo.');

        $context = new BuildVoiceAgentLeadContextAction(agent: $followUp->refresh(), phone: $phone)->execute();

        $this->assertStringContainsString('Wants the Nano Pro demo.', $context['context_info']);
    }

    public function testHistoryWrittenBeforeAgentsWereRecordedIsLeftOut(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $result = new CaptureVoiceCallerAction(agent: $agent, phone: $phone, direction: 'inbound')->execute();
        new ContactHistoryService()->record(
            entity: People::find($result['people_id']),
            channel: 'voice',
            direction: 'inbound',
            summary: 'An old call that names no agent.',
        );

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertStringNotContainsString('An old call', $context['summary']);
    }

    public function testAnotherAgentsTextsAreLeftOut(): void
    {
        $agent = $this->createAgent();
        $other = $this->createAgent();
        $phone = $this->uniquePhone();
        $result = new CaptureVoiceCallerAction(agent: $agent, phone: $phone, direction: 'inbound')->execute();
        $people = People::find($result['people_id']);
        $otherThread = $this->smsThread($other, $people);
        $this->attachTextMessage($people, 'Customer text to the other agent', fromAgent: false, channel: $otherThread);
        $this->attachTextMessage($people, 'Other agent reply', fromAgent: true, channel: $otherThread, agentId: $other->getId());
        $this->attachTextMessage($people, 'My own reply', fromAgent: true, agentId: $agent->getId());

        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertStringContainsString('My own reply', (string) $context['recent_messages']);
        $this->assertStringNotContainsString('other agent', (string) $context['recent_messages']);
        $this->assertStringNotContainsString('Other agent reply', (string) $context['recent_messages']);
    }

    private function captureSummary(Agent $agent, string $phone, string $text): void
    {
        new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            direction: 'outbound',
            summary: "[voice outbound 2026-12-30 14:00 UTC, conversation] {$text}",
        )->execute();
    }

    /**
     * An SMS conversation of $agent with the person: a channel with the agent's session on it, as the
     * SMS connector opens one.
     */
    private function smsThread(Agent $agent, People $people): Channel
    {
        $channel = Channel::firstOrCreate(
            [
                'apps_id' => $agent->app->getId(),
                'companies_id' => $agent->company->getId(),
                'slug' => 'sms-' . $agent->getId() . '-' . $people->getId(),
            ],
            ['name' => 'Sms ' . $people->getId(), 'description' => 'Test SMS thread', 'users_id' => auth()->user()->getId()]
        );
        Session::create([
            'apps_id' => $agent->app->getId(),
            'companies_id' => $agent->company->getId(),
            'agents_id' => $agent->getId(),
            'channel_id' => $channel->getId(),
            'entity_namespace' => People::class,
            'entity_id' => $people->getId(),
            'uuid' => (string) Str::uuid(),
            'user' => [],
            'content' => [],
            'is_deleted' => 0,
        ]);

        return $channel;
    }

    private function attachTextMessage(
        People $people,
        string $text,
        bool $fromAgent,
        ?Channel $channel = null,
        ?int $agentId = null,
    ): void {
        $app = app(Apps::class);

        $message = new CreateMessageAction(
            new MessageInput(
                app: $app,
                company: $people->company,
                user: auth()->user(),
                type: MessageTypeService::getOrCreate($app, 'twilio-sms'),
                message: array_filter(
                    ['content' => $text, 'from_ia' => $fromAgent, 'from_me' => $fromAgent, 'agent_id' => $agentId],
                    fn (mixed $value): bool => $value !== null
                ),
                is_public: 1,
            )
        )->execute();
        $message->addEntity($people);
        $channel?->addMessage($message);
    }

    private function captureName(Agent $agent, string $phone, ?string $name): People
    {
        $result = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            name: $name,
            direction: 'inbound',
        )->execute();

        return People::getByIdFromCompanyApp($result['people_id'], $agent->company, $agent->app);
    }

    /**
     * A second person on a number someone already has: the create path would otherwise fold them
     * into the first one.
     */
    private function personSharing(Agent $agent, string $phone, string $name): People
    {
        return new CreatePeopleAction(new PeopleDto(
            app: $agent->app,
            branch: $agent->company->defaultBranch,
            user: auth()->user(),
            firstname: $name,
            contacts: Contact::collect([[
                'value' => $phone,
                'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
                'weight' => 100,
            ]], DataCollection::class),
            address: Address::collect([], DataCollection::class),
            lastname: '',
            skipDuplicateContactCheck: true,
        ))->execute();
    }

    private function createAgent(): Agent
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        new Setup($app, $user, $company)->run();

        return Agent::factory()->withAppId($app->getId())->withCompanyId($company->getId())->create();
    }

    private function uniquePhone(): string
    {
        return '+1809' . random_int(1000000, 9999999);
    }
}
