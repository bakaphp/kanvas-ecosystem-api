<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Intelligence\Mutations\VoiceAgentCallerMutation;
use App\GraphQL\Intelligence\Queries\Agent\VoiceAgentTwilioQuery;
use Bouncer;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Services\FilesystemServices;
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
use Kanvas\Intelligence\Agents\Actions\Voice\RecordVoiceTranscriptAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Mockery;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;
use Tests\Traits\CreatesBareApps;

final class VoiceTranscriptMessagesTest extends TestCase
{
    use CreatesBareApps;
    use DatabaseTransactions;

    // ecosystem: the transcript file and its attachment rows.
    protected $connectionsToTransact = [null, 'crm', 'social', 'ecosystem'];

    private const array TURNS = [
        ['role' => 'agent', 'text' => 'Hi, this is Sally from the dealership.'],
        ['role' => 'customer', 'text' => 'I want to see the 2021 Civic tomorrow.'],
        ['role' => 'agent', 'text' => 'Tuesday at 4 PM works. See you then.'],
    ];

    private const string SUMMARY = '[voice inbound 2026-11-24 19:27 UTC, conversation] Rafael wants to see '
        . 'the 2021 Civic; booked for Tuesday at 4 PM.';

    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        // Every recorded call uploads its transcript: keep it off the real storage.
        $this->disk = Storage::fake('voice-transcripts');
        $storage = Storage::partialMock();
        $storage->shouldReceive('build')->andReturn($this->disk)->byDefault();
        $storage->set(FilesystemServices::PLATFORM_DISK, $this->disk);
    }

    public function testTheSummaryIsFollowedByItsSections(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $this->recordWithLists(
            $agent,
            $phone,
            'CAsections',
            [
                'actionItems' => ['Agent: text the price of the Civic', 'Rafael: bring the trade-in title'],
                'keyQuestions' => ['Do you finance?'],
            ]
        );

        $this->assertSame(
            self::SUMMARY . "\n\n"
            . "Action items:\n- Agent: text the price of the Civic\n- Rafael: bring the trade-in title\n\n"
            . "Key questions:\n- Do you finance?",
            $this->messagesOn($people)->first()->message['content'],
        );
    }

    public function testListsAreCleanedAndCapped(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);
        $many = array_map(fn (int $i): string => "Topic {$i}", range(1, 15));

        $this->recordWithLists(
            $agent,
            $phone,
            'CAclean',
            [
                'actionItems' => ['  ', 'Agent: call back', 'Agent: call back', 42, str_repeat('x', 400)],
                'topics' => $many,
            ]
        );

        $content = (string) $this->messagesOn($people)->first()->message['content'];
        $this->assertStringContainsString(
            "Action items:\n- Agent: call back\n- " . str_repeat('x', 300) . "\n\n",
            $content
        );
        $this->assertSame(1, substr_count($content, 'Agent: call back'));
        $this->assertStringContainsString('- Topic 10', $content);
        $this->assertStringNotContainsString('- Topic 11', $content);
        $this->assertStringNotContainsString('Key questions:', $content);
    }

    public function testListsWithoutASummaryAreLeftOut(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $this->recordWithLists(
            $agent,
            $phone,
            'CAnosumlists',
            ['topics' => ['Civic']],
            summary: null
        );

        $content = (string) $this->messagesOn($people)->first()->message['content'];
        $this->assertStringStartsWith('Agent: Hi, this is Sally', $content);
    }

    public function testTheTranscriptIsAttachedAsAMarkdownFile(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone, name: 'Rafael White');

        $this->recordWithLists(
            $agent,
            $phone,
            'CAfile',
            ['keyQuestions' => ['Do you finance?']]
        );

        $files = $this->messagesOn($people)->first()->files()->get();
        $this->assertCount(1, $files);
        $this->assertSame(
            'call-inbound-rafael-white-' . now('UTC')->format('Y-m-d') . '.md',
            $files->first()->name
        );

        $paths = $this->disk->allFiles();
        $this->assertCount(1, $paths);
        $document = (string) $this->disk->get($paths[0]);
        $this->assertStringStartsWith('Call (inbound) with Rafael White on ', $document);
        $this->assertStringContainsString(
            "Participants: Rafael White ({$phone}), {$agent->name} (AI agent)",
            $document
        );
        $this->assertStringContainsString(self::SUMMARY . "\n\nKey questions:\n- Do you finance?", $document);
        $this->assertStringContainsString(
            "Transcript:\nAgent: Hi, this is Sally from the dealership.\n"
            . 'Customer: I want to see the 2021 Civic tomorrow.',
            $document
        );
    }

    public function testACallerWithoutANameIsNamedByTheLastDigits(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        // Capture stores an unnamed caller with the phone as a placeholder first name.
        $people = $this->capture($agent, $phone);

        $this->record($agent, $phone, 'CAnoname');

        $this->assertSame(
            'call-inbound-' . substr($phone, -4) . '-' . now('UTC')->format('Y-m-d') . '.md',
            $this->messagesOn($people)->first()->files()->first()->name
        );
    }

    public function testACallerFiledAsUnknownIsUnnamed(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);
        $people->updateQuietly(['firstname' => 'Unknown', 'lastname' => '']);

        $this->record($agent, $phone, 'CAunknown');

        $file = $this->messagesOn($people)->first()->files()->first();
        $document = (string) $this->disk->get($this->disk->allFiles()[0]);
        $this->assertSame(
            'call-inbound-' . substr($phone, -4) . '-' . now('UTC')->format('Y-m-d') . '.md',
            $file->name
        );
        $this->assertStringStartsWith('Call (inbound) with the caller on ', $document);
    }

    public function testACallWithoutADirectionIsFiledAsVoice(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone, name: 'Ana');

        new RecordVoiceTranscriptAction(
            agent: $agent,
            phone: $phone,
            callSid: 'CAnodirection' . $phone,
            turns: self::TURNS,
            summary: self::SUMMARY,
        )->execute();

        $this->assertSame(
            'call-voice-ana-' . now('UTC')->format('Y-m-d') . '.md',
            $this->messagesOn($people)->first()->files()->first()->name
        );
    }

    public function testResendingACallUploadsNoSecondFile(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $this->record($agent, $phone, 'CAresendfile');
        $this->record($agent, $phone, 'CAresendfile');

        $this->assertCount(1, $this->disk->allFiles());
        $this->assertSame(1, $this->messagesOn($people)->first()->files()->count());
    }

    public function testAStorageErrorStillSavesTheCall(): void
    {
        $refusing = Mockery::mock(FilesystemAdapter::class);
        $refusing->shouldReceive('exists')->andReturn(false);
        $refusing->shouldReceive('put', 'putFileAs')->andReturn(false);
        $storage = Storage::partialMock();
        $storage->shouldReceive('build')->andReturn($refusing);
        $storage->set(FilesystemServices::PLATFORM_DISK, $refusing);

        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $result = $this->record($agent, $phone, 'CAnostorage');

        $this->assertSame('success', $result['status']);
        $message = $this->messagesOn($people)->first();
        $this->assertSame(self::SUMMARY, $message->message['content']);
        $this->assertSame(self::TURNS, $message->message['transcript']);
        $this->assertSame(0, $message->files()->count());
    }

    public function testACallIsOneVoiceMessageOnThePerson(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $result = $this->record($agent, $phone, 'CAperson');

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $result['saved']);
        $this->assertNull($result['lead_id']);

        $messages = $this->messagesOn($people);
        $this->assertCount(1, $messages);
        $message = $messages->first();
        $this->assertSame('voice', $message->messageType->verb);
        $this->assertSame(self::SUMMARY, $message->message['content']);
        $this->assertSame(self::TURNS, $message->message['transcript']);
        $this->assertTrue($message->message['from_ia']);
        $this->assertSame(MessageSenderTypeEnum::AGENT->value, $message->sender_type);
        $this->assertSame($people->getId(), $message->people_id);
    }

    public function testTheCallIsFiledOnTheLeadToo(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone, wantsAppointment: true);
        $lead = Lead::find($this->record($agent, $phone, 'CAlead')['lead_id']);

        $this->assertNotNull($lead);
        $this->assertCount(1, $this->messagesOn($lead));
        $this->assertCount(1, $this->messagesOn($people));
    }

    public function testResendingACallSavesNothingTwice(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $this->record($agent, $phone, 'CAresend');
        $again = $this->record($agent, $phone, 'CAresend');

        $this->assertSame(0, $again['saved']);
        $this->assertCount(1, $this->messagesOn($people));
    }

    public function testTheNextContactReadsTheCallAsTheAgents(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);
        $this->attachText($people, 'Is the Civic still available?');

        $this->record($agent, $phone, 'CAnext');
        $context = new BuildVoiceAgentLeadContextAction(agent: $agent, phone: $phone)->execute();

        $this->assertStringContainsString(
            '[' . $agent->spokenName() . '] ' . self::SUMMARY,
            $context['recent_messages']
        );
    }

    public function testWithoutASummaryTheTranscriptIsTheContent(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $this->record(
            $agent,
            $phone,
            'CAnosummary',
            summary: null,
        );

        $this->assertSame(
            "Agent: Hi, this is Sally from the dealership.\n"
            . "Customer: I want to see the 2021 Civic tomorrow.\n"
            . 'Agent: Tuesday at 4 PM works. See you then.',
            $this->messagesOn($people)->first()->message['content'],
        );
    }

    public function testANumberWithNoPersonGetsOne(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();

        $result = $this->record($agent, $phone, 'CAnobody');

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $result['saved']);
        $this->assertNull($result['lead_id']);
        $people = People::find($result['people_id']);
        $this->assertNotNull($people);
        $this->assertSame($people->getId(), VoiceCallerLookupService::find($agent->app, $agent->company, $phone)?->getId());
        $this->assertCount(1, $this->messagesOn($people));
    }

    public function testAWithheldNumberIsSkipped(): void
    {
        $result = $this->record($this->createAgent(), 'anonymous', 'CAwithheld');

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('no_caller_number', $result['reason']);
    }

    public function testTheCallGoesOnThePersonItWasPlacedFor(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        // Two people share the number; the lookup by number alone prefers the one with a lead.
        $withLead = $this->capture($agent, $phone, wantsAppointment: true);
        $dialed = $this->personSharing($agent, $phone, 'Dialed');

        $result = new RecordVoiceTranscriptAction(
            agent: $agent,
            phone: $phone,
            callSid: 'CAdialed' . $phone,
            turns: self::TURNS,
            direction: 'outbound',
            summary: self::SUMMARY,
            peopleId: $dialed->getId(),
        )->execute();

        $this->assertSame($dialed->getId(), $result['people_id']);
        $this->assertNull($result['lead_id']);
        $this->assertCount(1, $this->messagesOn($dialed));
        $this->assertCount(0, $this->messagesOn($withLead));
    }

    public function testBlankAndUnknownTurnsAreDropped(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        new RecordVoiceTranscriptAction(
            agent: $agent,
            phone: $phone,
            callSid: 'CAblank' . $phone,
            turns: [
                ['role' => 'customer', 'text' => '   '],
                ['role' => 'system', 'text' => 'You are an agent.'],
                ['role' => 'customer', 'text' => 'Hello?'],
            ],
        )->execute();

        $message = $this->messagesOn($people)->first();
        $this->assertSame('Customer: Hello?', $message->message['content']);
        $this->assertSame([['role' => 'customer', 'text' => 'Hello?']], $message->message['transcript']);
    }

    public function testACallWithNothingSaidIsSkipped(): void
    {
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);

        $result = new RecordVoiceTranscriptAction(
            agent: $agent,
            phone: $phone,
            callSid: 'CAsilent' . $phone,
            turns: [['role' => 'customer', 'text' => '  ']],
        )->execute();

        $this->assertSame('nothing_said', $result['reason']);
        $this->assertCount(0, $this->messagesOn($people));
    }

    public function testTheMutationFilesACrossAppAgentsCallInTheAgentsApp(): void
    {
        config(['kanvas.voice_runtime.api_token' => 'runtime-token', 'kanvas.voice_runtime.cross_app' => true]);
        request()->headers->set(VoiceAgentTwilioQuery::TOKEN_HEADER, 'runtime-token');
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $people = $this->capture($agent, $phone);
        $agentApp = app(Apps::class);
        $runtimeApp = $this->createBareApp();
        // The runtime's key belongs to another app, whose scope has no Admin role for the agent's app.
        app()->scoped(Apps::class, fn () => $runtimeApp);
        Bouncer::scope()->to('app_0_company_0');

        try {
            $result = new VoiceAgentCallerMutation()->recordTranscript(null, [
                'agent_uuid' => $agent->uuid,
                'phone' => $phone,
                'call_sid' => 'CAcrossapp' . $phone,
                'turns' => self::TURNS,
            ]);
        } finally {
            app()->scoped(Apps::class, fn () => $agentApp);
            Bouncer::scope()->to(RolesEnums::getScope($agentApp));
        }

        $this->assertSame('success', $result['status']);
        $this->assertCount(1, $this->messagesOn($people));
    }

    public function testTheMutationRefusesAnAppKeyWithoutTheRuntimeToken(): void
    {
        config(['kanvas.voice_runtime.api_token' => 'runtime-token']);
        request()->headers->set(VoiceAgentTwilioQuery::TOKEN_HEADER, 'wrong');

        $this->expectException(AuthorizationException::class);

        new VoiceAgentCallerMutation()->recordTranscript(null, [
            'agent_uuid' => $this->createAgent()->uuid,
            'phone' => $this->uniquePhone(),
            'call_sid' => 'CAtoken',
            'turns' => self::TURNS,
        ]);
    }

    public function testTheMutationFilesTheCallOnThePeopleIdItIsGiven(): void
    {
        config(['kanvas.voice_runtime.api_token' => 'runtime-token']);
        request()->headers->set(VoiceAgentTwilioQuery::TOKEN_HEADER, 'runtime-token');
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $other = $this->capture($agent, $phone, wantsAppointment: true);
        $dialed = $this->personSharing($agent, $phone, 'Dialed');

        $result = new VoiceAgentCallerMutation()->recordTranscript(null, [
            'agent_uuid' => $agent->uuid,
            'phone' => $phone,
            'call_sid' => 'CApeopleid' . $phone,
            'direction' => 'outbound',
            'turns' => self::TURNS,
            'summary' => self::SUMMARY,
            'people_id' => (string) $dialed->getId(),
        ]);

        $this->assertSame($dialed->getId(), $result['people_id']);
        $this->assertCount(1, $this->messagesOn($dialed));
        $this->assertCount(0, $this->messagesOn($other));
    }

    public function testTheMutationRecordsForTheRuntime(): void
    {
        config(['kanvas.voice_runtime.api_token' => 'runtime-token']);
        request()->headers->set(VoiceAgentTwilioQuery::TOKEN_HEADER, 'runtime-token');
        $agent = $this->createAgent();
        $phone = $this->uniquePhone();
        $this->capture($agent, $phone);

        $result = new VoiceAgentCallerMutation()->recordTranscript(null, [
            'agent_uuid' => $agent->uuid,
            'phone' => $phone,
            'call_sid' => 'CAruntime',
            'direction' => 'inbound',
            'turns' => self::TURNS,
            'summary' => self::SUMMARY,
            'action_items' => ['Agent: confirm Tuesday at 4 PM'],
            'topics' => ['2021 Civic'],
        ]);

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $result['saved']);
        $message = Message::query()
            ->where('slug', 'voice-CAruntime')
            ->latest('id')
            ->first();
        $this->assertStringEndsWith(
            "Action items:\n- Agent: confirm Tuesday at 4 PM\n\nTopics:\n- 2021 Civic",
            (string) $message->message['content']
        );
    }

    private function record(
        Agent $agent,
        string $phone,
        string $callSid,
        ?string $summary = self::SUMMARY,
    ): array {
        return new RecordVoiceTranscriptAction(
            agent: $agent,
            phone: $phone,
            callSid: $callSid . $phone,
            turns: self::TURNS,
            direction: 'inbound',
            summary: $summary,
        )->execute();
    }

    /**
     * @param array{actionItems?: list<mixed>, keyQuestions?: list<mixed>, topics?: list<mixed>} $lists
     */
    private function recordWithLists(
        Agent $agent,
        string $phone,
        string $callSid,
        array $lists,
        ?string $summary = self::SUMMARY,
    ): array {
        return new RecordVoiceTranscriptAction(
            agent: $agent,
            phone: $phone,
            callSid: $callSid . $phone,
            turns: self::TURNS,
            direction: 'inbound',
            summary: $summary,
            actionItems: $lists['actionItems'] ?? [],
            keyQuestions: $lists['keyQuestions'] ?? [],
            topics: $lists['topics'] ?? [],
        )->execute();
    }

    private function capture(
        Agent $agent,
        string $phone,
        bool $wantsAppointment = false,
        ?string $name = null
    ): People {
        $result = new CaptureVoiceCallerAction(
            agent: $agent,
            phone: $phone,
            name: $name,
            direction: 'inbound',
            wantsAppointment: $wantsAppointment,
        )->execute();
        $this->assertSame('success', $result['status']);

        return People::find($result['people_id']);
    }

    private function attachText(People $people, string $text): void
    {
        $app = app(Apps::class);
        new CreateMessageAction(
            new MessageInput(
                app: $app,
                company: $people->company,
                user: auth()->user(),
                type: MessageTypeService::getOrCreate($app, 'twilio-sms'),
                message: ['content' => $text, 'from_ia' => false, 'from_me' => false],
                is_public: 1,
            )
        )->execute()->addEntity($people);
    }

    /**
     * @return Collection<int, Message>
     */
    private function messagesOn(People|Lead $entity): Collection
    {
        $ids = AppModuleMessage::query()->forEntity($entity)->pluck('message_id');

        return Message::query()->whereIn('id', $ids)->orderBy('id')->get()->toBase();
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
