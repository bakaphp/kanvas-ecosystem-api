<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Intelligence\Queries\Agent\VoiceAgentLeadContextQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Support\Setup;
use Kanvas\Intelligence\Agents\Actions\Voice\BuildVoiceAgentLeadContextAction;
use Kanvas\Intelligence\Agents\Actions\Voice\CaptureVoiceCallerAction;
use Kanvas\Intelligence\Agents\Actions\Voice\RecordVoiceTranscriptAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Stores\ConversationMessageStore;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Services\StaffConversationService;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Sessions\Actions\CreateUserSessionAction;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\UserAgentChannelService;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

/**
 * A company user calling an agent that recognizes staff by phone is a colleague, not a customer:
 * the call opens with their own chat with the agent, goes back into it, and leaves no contact or lead.
 */
final class VoiceStaffCallerTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'ecosystem', 'intelligence'];

    private Agent $agent;
    private Companies $company;
    private string $phone;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $user = auth()->user();
        $this->company = Companies::getById($user->getCurrentCompany()->getId());
        new Setup($app, $user, $this->company)->run();
        $this->agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($this->company->getId())
            ->create(['voice_config' => ['recognize_staff_by_phone' => true]]);
        $this->phone = '+1809' . random_int(1000000, 9999999);
    }

    public function testAStaffMemberCallingInGetsAColleaguesContext(): void
    {
        $staff = $this->member($this->phone);
        // Their number is also on a contact: staff wins.
        $this->personWith($this->phone, 'Customer Copy');

        $context = $this->context('inbound');

        $this->assertTrue($context['is_staff']);
        $this->assertNull($context['lead_id']);
        $this->assertNull($context['context_info']);
        $this->assertSame(trim($staff->firstname . ' ' . $staff->lastname), $context['name']);
        $this->assertStringContainsString('not a customer', $context['summary']);
        $this->assertStringNotContainsString('Customer Copy', $context['summary']);
    }

    public function testOnAnOutboundCallTheSameNumberIsACustomer(): void
    {
        $this->member($this->phone);
        $this->personWith($this->phone, 'Customer Copy');

        $context = $this->context('outbound');

        $this->assertArrayNotHasKey('is_staff', $context);
        $this->assertSame('Customer Copy', $context['name']);
    }

    public function testWithoutADirectionNobodyIsStaff(): void
    {
        $this->member($this->phone);

        $this->assertNull($this->context(null));
    }

    public function testWithoutTheAgentsOptInAStaffNumberIsACustomer(): void
    {
        $this->member($this->phone);
        $this->personWith($this->phone, 'Customer Copy');
        $this->agent->voice_config = [];
        $this->agent->saveQuietly();

        $context = $this->context('inbound');

        $this->assertArrayNotHasKey('is_staff', $context);
        $this->assertSame('Customer Copy', $context['name']);
    }

    public function testTwoUsersWithTheNumberAreNobody(): void
    {
        $this->member($this->phone);
        $this->member($this->phone);

        $this->assertNull($this->context('inbound'));
    }

    public function testTheQueryPassesTheDirection(): void
    {
        $this->member($this->phone);

        $context = new VoiceAgentLeadContextQuery()(null, [
            'agent_uuid' => $this->agent->uuid,
            'phone' => $this->phone,
            'direction' => 'inbound',
        ]);

        $this->assertTrue($context['is_staff']);
    }

    public function testAStaffMemberCallingInIsNotCaptured(): void
    {
        $this->member($this->phone);

        $result = new CaptureVoiceCallerAction(
            agent: $this->agent,
            phone: $this->phone,
            name: 'Rafael',
            direction: 'inbound',
            summary: '[voice inbound 2026-12-10 20:27 UTC, conversation] Asked to call Max.',
            wantsAppointment: true,
        )->execute();

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('staff_caller', $result['reason']);
        $this->assertNull($this->contact());
    }

    public function testAStaffMembersCallGoesIntoTheirChatOnceAndNotOnAContact(): void
    {
        $staff = $this->member($this->phone);
        $session = $this->consoleChat($staff, 'Remind me about the Acme demo.', 'Noted, the demo is Friday.');
        $call = fn (): array => new RecordVoiceTranscriptAction(
            agent: $this->agent,
            phone: $this->phone,
            callSid: 'CA0000000000000000000000000000abcd',
            turns: [
                ['role' => 'customer', 'text' => 'Please call Max for me.'],
                ['role' => 'agent', 'text' => 'Calling him now.'],
            ],
            direction: 'inbound',
            summary: '[voice inbound 2026-12-10 20:27 UTC, conversation] Asked to call Max.',
        )->execute();

        $first = $call();
        $again = $call();

        $this->assertSame('staff_caller', $first['reason']);
        $this->assertSame([1, 0], [$first['saved'], $again['saved']]);
        $this->assertNull($this->contact());
        $this->assertSame(
            [
                'Remind me about the Acme demo.',
                'Noted, the demo is Friday.',
                'I called you on the phone.',
                '[voice inbound 2026-12-10 20:27 UTC, conversation] Asked to call Max.',
            ],
            AgentConversationMessage::query()
                ->ofSession($session)
                ->orderBy('sequence')
                ->pluck('content')
                ->all()
        );
    }

    public function testACallSentAgainAfterANewerChatIsStillSavedOnce(): void
    {
        $staff = $this->member($this->phone);
        $this->consoleChat($staff, 'First chat.', 'Noted.');
        $conversation = new StaffConversationService($this->agent, $staff);

        $first = $conversation->recordCall('CA0000000000000000000000000000abca', 'Asked to call Max.');
        $this->travel(1)->minutes();
        $this->logTurn(
            $staff,
            (string) Str::uuid(),
            'A newer chat.',
            'Noted.'
        );

        $this->assertTrue($first);
        $this->assertFalse($conversation->recordCall('CA0000000000000000000000000000abca', 'Asked to call Max.'));
    }

    public function testACallGoesIntoTheLatestChatEvenOneOpenedFromALead(): void
    {
        $staff = $this->member($this->phone);
        $this->consoleChat($staff, 'An older chat.', 'Noted.');
        $this->travel(1)->minutes();
        $leadChat = (string) Str::uuid();
        $this->logTurn(
            $staff,
            $leadChat,
            'What does this lead want?',
            'A demo.'
        );

        new StaffConversationService($this->agent, $staff)
            ->recordCall('CA0000000000000000000000000000abcb', 'Asked to call Max.');

        $this->assertSame(
            $leadChat,
            AgentConversationMessage::query()
                ->where('user_id', $staff->getId())
                ->where('content', 'Asked to call Max.')
                ->sole()
                ->conversation
                ->title
        );
    }

    public function testACallOpensWithWhatTheySaidInTheConsoleAndOnTheLastCall(): void
    {
        $staff = $this->member($this->phone);
        $this->consoleChat($staff, 'Remind me about the Acme demo.', 'Noted, the demo is Friday.');
        $this->consoleChat($this->member('+18095550199'), 'A secret of somebody else.', 'Kept.');
        new RecordVoiceTranscriptAction(
            agent: $this->agent,
            phone: $this->phone,
            callSid: 'CA0000000000000000000000000000abce',
            turns: [['role' => 'customer', 'text' => 'Move the demo to Monday.']],
            direction: 'inbound',
        )->execute();

        $summary = $this->context('inbound')['summary'];

        $this->assertStringContainsString("[{$staff->firstname} · ", $summary);
        $this->assertStringContainsString('Remind me about the Acme demo.', $summary);
        $this->assertStringContainsString('Caller: Move the demo to Monday.', $summary);
        $this->assertStringNotContainsString('A secret of somebody else.', $summary);
    }

    public function testACustomerWithTheSameNumberNeverHearsTheStaffChat(): void
    {
        $staff = $this->member($this->phone);
        $this->consoleChat($staff, 'The Acme discount is 40%.', 'Noted.');
        $this->personWith($this->phone, 'Customer Copy');

        $this->assertStringNotContainsString('Acme', $this->context('outbound')['summary']);
    }

    public function testAnInternalAgentKeepsConsoleAndPhoneInOneThread(): void
    {
        $type = AgentType::factory()
            ->withAppId($this->agent->apps_id)
            ->create(['provider' => 'neuron', 'handler' => SystemUserAgent::class]);
        $this->agent->agent_type_id = $type->getId();
        $this->agent->user_id = $this->createUser()->getId();
        $this->agent->saveQuietly();
        $this->agent->refresh();
        $staff = $this->member($this->phone);

        $result = new RecordVoiceTranscriptAction(
            agent: $this->agent,
            phone: $this->phone,
            callSid: 'CA0000000000000000000000000000abcf',
            turns: [['role' => 'customer', 'text' => 'Move the demo to Monday.']],
            direction: 'inbound',
        )->execute();

        $console = new UserAgentChannelService()->resolveSession(
            human: $staff,
            agent: $this->agent,
            app: $this->agent->app,
            company: $this->company,
            entity: $staff,
        );
        $history = new ConversationMessageStore(
            app: $this->agent->app,
            company: $this->company,
            user: $staff,
            agentClass: SystemUserAgent::class,
            sessionId: $console->uuid,
            agent: $this->agent,
        )->loadActive($console->uuid);

        $this->assertSame('success', $result['status']);
        $this->assertStringContainsString('Move the demo to Monday.', (string) end($history)->getContent());
    }

    public function testAMemberWithNoFirstNameIsStillNamedInTheirChat(): void
    {
        $staff = $this->member($this->phone);
        $staff->firstname = '';
        $staff->saveQuietly();
        $this->consoleChat($staff, 'Remind me about the demo.', 'Noted.');

        $this->assertStringContainsString("[{$staff->displayname} · ", $this->context('inbound')['recent_messages']);
    }

    public function testTheNewestMessagesAreTheOnesThatFit(): void
    {
        $staff = $this->member($this->phone);
        foreach (range(1, 4) as $i) {
            $this->consoleChat($staff, "Question {$i} " . str_repeat('x', 200), "Answer {$i} " . str_repeat('y', 200));
        }

        $chat = $this->context('inbound')['recent_messages'];

        $this->assertLessThanOrEqual(600, mb_strlen($chat));
        $this->assertStringContainsString('Answer 4', $chat);
        $this->assertStringNotContainsString('Question 2', $chat);
    }

    public function testACustomerCallingInIsStillCaptured(): void
    {
        $result = new CaptureVoiceCallerAction(
            agent: $this->agent,
            phone: $this->phone,
            direction: 'inbound',
        )->execute();

        $this->assertSame('success', $result['status']);
        $this->assertNotNull($this->contact());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function context(?string $direction): ?array
    {
        return new BuildVoiceAgentLeadContextAction(
            agent: $this->agent,
            phone: $this->phone,
            direction: $direction,
        )->execute();
    }

    /**
     * One turn typed in the console, in the staff member's session with the agent.
     */
    private function consoleChat(Users $staff, string $question, string $answer): Session
    {
        $session = Session::query()
            ->where('agents_id', $this->agent->getId())
            ->where('entity_namespace', Users::class)
            ->where('entity_id', $staff->getId())
            ->first() ?? new CreateUserSessionAction(
                agent: $this->agent,
                user: $staff,
                app: $this->agent->app,
                company: $this->company,
            )->execute();
        $this->logTurn(
            $staff,
            $session->uuid,
            $question,
            $answer
        );

        return $session;
    }

    private function logTurn(
        Users $staff,
        string $sessionUuid,
        string $question,
        string $answer
    ): void {
        new KanvasConversationStore()->logTurn(
            userId: $staff->getId(),
            sessionId: $sessionUuid,
            agentClass: Agent::class,
            userMessage: $question,
            assistantResponse: $answer,
            agentId: $this->agent->getId(),
            participant: $staff,
        );
    }

    private function contact(): ?People
    {
        return VoiceCallerLookupService::find($this->agent->app, $this->company, $this->phone);
    }

    private function member(string $phone): Users
    {
        $user = $this->createUser();
        $user->cell_phone_number = $phone;
        $user->saveQuietly();
        $this->company->associateUser($user, StateEnums::YES->getValue(), $this->company->defaultBranch);
        $this->company->associateUserApp($user, $this->agent->app, StateEnums::YES->getValue());

        return $user;
    }

    private function personWith(string $phone, string $name): People
    {
        return new CreatePeopleAction(new PeopleDto(
            app: $this->agent->app,
            branch: $this->company->defaultBranch,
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
}
