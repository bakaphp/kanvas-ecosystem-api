<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Actions\Voice\BuildVoiceAgentLeadContextAction;
use Kanvas\Intelligence\Agents\Actions\Voice\RecordVoiceTranscriptAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RequestCallAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallingHours;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

/**
 * A call requested to a colleague (request_call(user_id)) runs and reports as a colleague's call:
 * the call finds the contact it was filed on through its request ref, even without the dialed
 * number; that call's context is a staff member's with the brief and no lead; its transcript only
 * tells the requester how it went. Dev, 2026-12-22: the colleague's contact lacked the profile phone,
 * so the call fell back to an old lead with that number and got no brief.
 */
final class ColleagueRequestedCallTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem', 'intelligence'];

    private Apps $testApp;
    private Companies $company;
    private Agent $caller;
    private string $surname;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'kanvas.voice_runtime.url' => 'https://voice.test',
            'kanvas.voice_runtime.api_token' => 'runtime-token',
        ]);
        Http::fake(['*/outbound' => Http::response(['call_id' => 'call_9', 'status' => 'queued'], 202)]);

        $this->testApp = app(Apps::class);
        $this->company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
        $this->caller = Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'name' => 'Calling agent',
                'is_active' => true,
                'voice_config' => ['phone_number' => '+15312334854', 'requested_calls' => true, 'language' => 'en'],
            ]);
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, $this->caller->getId());
        $this->company->del(ConfigurationEnum::VOICE_CALLING_HOURS->value);
        $this->company->del(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value);
        $this->company->del('work_hours');
        $this->company->del(ConfigurationEnum::AI_AGENT_USER_ID->value);
        $this->surname = 'Colleaguetest' . random_int(100000, 999999);

        $this->travelTo(Carbon::parse('2026-12-08 10:00', new CallingHours($this->company)->timezone()));
    }

    protected function tearDown(): void
    {
        $this->company->del(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value);

        parent::tearDown();
    }

    public function testAColleaguesContactGetsTheirProfilePhoneOnce(): void
    {
        $max = $this->member('+18095550301');
        $contact = $this->contact([
            [$max->email, ContactTypeEnum::EMAIL],
            ['+18095550399', ContactTypeEnum::CELLPHONE],
        ]);

        $this->request($max);
        $this->request($max);

        $phones = $contact->contacts()
            ->where('contacts_types_id', ContactTypeEnum::CELLPHONE->value)
            ->pluck('value')
            ->map(fn (mixed $value): string => Str::digitsOnly((string) $value))
            ->all();
        $this->assertEqualsCanonicalizing(['18095550399', '18095550301'], $phones);
    }

    public function testTheRequestedPersonIsFoundByTheRefWithoutTheNumber(): void
    {
        $named = $this->contact([['named-' . $this->surname . '@example.com', ContactTypeEnum::EMAIL]]);
        $sameNumber = $this->contact([['+18095550302', ContactTypeEnum::CELLPHONE]]);
        new CallRequestLog($named)->add([
            'ref' => 'call:known',
            'agent_id' => $this->caller->getId(),
            'status' => 'placed',
        ]);

        $byRef = $this->resolve($named, 'call:known');
        $wrongRef = $this->resolve($named, 'call:other');
        $noRef = $this->resolve($named, null);

        $this->assertSame($named->getId(), $byRef?->getId());
        $this->assertSame($sameNumber->getId(), $wrongRef?->getId());
        $this->assertSame($sameNumber->getId(), $noRef?->getId());
    }

    public function testAColleagueCallOpensAsAStaffCallWithTheBrief(): void
    {
        $max = $this->member('+18095550303');
        // An older record with Max's number, as the lead on dev was: the call must not land on it.
        $this->contact([['+18095550303', ContactTypeEnum::CELLPHONE]], firstname: 'Old');
        $colleague = $this->contact([[$max->email, ContactTypeEnum::EMAIL]]);
        $placed = $this->request($max, confirmed: true);
        $this->assertSame($colleague->getId(), $placed['person']['people_id']);
        $ref = $this->refOf($placed['person']['people_id']);

        $context = new BuildVoiceAgentLeadContextAction(
            $this->caller,
            '+18095550303',
            $placed['person']['people_id'],
            $ref,
            'outbound'
        )->execute();

        $this->assertNotNull($context);
        $this->assertTrue($context['is_staff']);
        $this->assertNull($context['lead_id']);
        $this->assertNull($context['context_info']);
        $this->assertSame('Max ' . $this->surname, $context['name']);
        $this->assertNotEmpty($context['call_brief']);
        $this->assertStringContainsString('You called them because a colleague asked you to', $context['summary']);
    }

    public function testAColleagueWhoLeftIsNotAnsweredAsStaff(): void
    {
        $max = $this->member('+18095550304');
        $placed = $this->request($max, confirmed: true);
        $ref = $this->refOf($placed['person']['people_id']);
        UsersAssociatedApps::query()
            ->where('users_id', $max->getId())
            ->where('companies_id', $this->company->getId())
            ->where('apps_id', $this->testApp->getId())
            ->update(['is_active' => 0]);

        $context = new BuildVoiceAgentLeadContextAction(
            $this->caller,
            '+18095550304',
            $placed['person']['people_id'],
            $ref,
            'outbound'
        )->execute();

        $this->assertArrayNotHasKey('is_staff', $context ?? []);
    }

    public function testAColleagueCallOnlyReportsToItsRequest(): void
    {
        $max = $this->member('+18095550305');
        $placed = $this->request($max, confirmed: true);
        $peopleId = $placed['person']['people_id'];
        $ref = $this->refOf($peopleId);

        $result = new RecordVoiceTranscriptAction(
            agent: $this->caller,
            phone: '+18095550305',
            callSid: 'CAcolleague' . $this->surname,
            turns: [
                ['role' => 'agent', 'text' => 'Rafael asked me to call you.'],
                ['role' => 'customer', 'text' => 'Thanks.'],
            ],
            direction: 'outbound',
            summary: '[voice outbound 2026-12-08 15:00 UTC, conversation] Max got the message.',
            peopleId: $peopleId,
            requestRef: $ref,
            outcome: 'conversation',
        )->execute();

        $this->assertSame('success', $result['status']);
        $this->assertSame('colleague_call', $result['reason']);
        $this->assertNull($result['lead_id']);
        $this->assertFalse(Message::query()->where('slug', 'voice-CAcolleague' . $this->surname)->exists());
        $entry = new CallRequestLog(People::getById($peopleId))->find($ref);
        $this->assertSame('answered', $entry['status']);
        $this->assertStringContainsString('Max got the message.', $entry['summary']);
    }

    /**
     * @return array<string, mixed>
     */
    private function request(Users $member, bool $confirmed = false): array
    {
        return new RequestCallAction(new CallRequest(
            requester: auth()->user(),
            app: $this->testApp,
            company: $this->company,
            reason: 'tell him the demo moved to Friday',
            confirmed: $confirmed,
            userId: $member->getId(),
        ))->execute();
    }

    private function resolve(People $named, ?string $ref): ?People
    {
        return VoiceCallerLookupService::resolve(
            $this->testApp,
            $this->company,
            '+18095550302',
            $named->getId(),
            $ref
        );
    }

    private function refOf(int $peopleId): string
    {
        $entries = new CallRequestLog(People::getById($peopleId))->entries();
        $this->assertNotEmpty($entries);

        return (string) $entries[0]['ref'];
    }

    private function member(?string $phone): Users
    {
        $user = $this->createUser();
        $user->firstname = 'Max';
        $user->lastname = $this->surname;
        $user->cell_phone_number = $phone;
        $user->phone_number = null;
        $user->saveQuietly();
        $this->company->associateUser($user, StateEnums::YES->getValue(), $this->company->defaultBranch);
        $this->company->associateUserApp($user, $this->testApp, StateEnums::YES->getValue());

        return $user;
    }

    /**
     * @param list<array{0: string, 1: ContactTypeEnum}> $contacts
     */
    private function contact(array $contacts, string $firstname = 'Max'): People
    {
        return new CreatePeopleAction(new PeopleDto(
            app: $this->testApp,
            branch: $this->company->defaultBranch,
            user: auth()->user(),
            firstname: $firstname,
            contacts: Contact::collect(array_map(fn (array $contact): array => [
                'value' => $contact[0],
                'contacts_types_id' => $contact[1]->value,
                'weight' => 0,
            ], $contacts), DataCollection::class),
            address: Address::collect([], DataCollection::class),
            lastname: $this->surname,
            skipDuplicateContactCheck: true,
        ))->execute();
    }
}
