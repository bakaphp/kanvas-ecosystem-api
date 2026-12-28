<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Intelligence\Mutations\RequestedCallStatusMutation;
use App\GraphQL\Intelligence\Queries\Agent\VoiceAgentTwilioQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum as CompaniesConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Actions\Voice\BuildVoiceAgentLeadContextAction;
use Kanvas\Intelligence\Agents\Actions\Voice\RecordVoiceTranscriptAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\RequestCallTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\RequestedCallStatusTool;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RequestCallAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallingHours;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Intelligence\Agents\RequestedCalls\Subjects\InvoiceCallSubject;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Notifications\RequestedCallOutcomeNotification;
use Kanvas\NervousSystem\Capability\Enums\AgentAbilityEnum;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Plan\Support\WorkerToolPolicy;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Spatie\LaravelData\DataCollection;
use Tests\Stubs\Intelligence\CapturingSystemUserAgentStub;
use Tests\TestCase;

class RequestCallTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem', 'intelligence'];

    private Apps $testApp;
    private Companies $company;
    private Agent $caller;
    private string $runtime = 'answers';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'kanvas.voice_runtime.url' => 'https://voice.test',
            'kanvas.voice_runtime.api_token' => 'runtime-token',
        ]);
        Http::fake(['*/outbound' => fn () => match ($this->runtime) {
            'refuses' => Http::response(['error' => 'unavailable'], 500),
            'silent' => throw new ConnectionException('timed out'),
            default => Http::response(['call_id' => 'call_9', 'status' => 'queued'], 202),
        }]);

        $this->testApp = app(Apps::class);
        $this->company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
        $this->caller = $this->callingAgent('Calling agent');
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, $this->caller->getId());
        $this->company->del(ConfigurationEnum::VOICE_CALLING_HOURS->value);
        $this->company->del(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value);
        $this->company->del('work_hours');
        $this->company->del(ConfigurationEnum::AI_AGENT_USER_ID->value);

        // A Tuesday at 10:00 in the company's timezone: inside the default calling hours.
        $this->travelTo(Carbon::parse('2026-12-08 10:00', new CallingHours($this->company)->timezone()));
    }

    protected function tearDown(): void
    {
        // Company settings are cached past the test's transaction: don't leave an odd agent setting behind.
        $this->company->del(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value);
        $this->company->del(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value);

        parent::tearDown();
    }

    public function testTheBriefOpensWithWhoAskedAndWhy(): void
    {
        $maria = $this->person('María', '8095550140');
        $placed = $this->request($maria);

        $brief = $this->leadContext($this->caller, $maria, $placed['request_ref'])['call_brief'];

        $requester = auth()->user()->fullName();
        $this->assertStringContainsString("on behalf of {$requester}", $brief);
        $this->assertStringContainsString("say that {$requester} asked you to call and pass on the reason", $brief);
        $this->assertStringContainsString('Earlier contacts are background', $brief);
        $this->assertStringContainsString('Do not start your own sales pitch', $brief);
        $this->assertStringContainsString('do not say an email, invite or message was sent', $brief);
    }

    public function testASpanishCallingAgentGetsTheBriefInSpanish(): void
    {
        $this->caller->voice_config = [...$this->caller->voice_config, 'language' => 'es'];
        $this->caller->saveOrFail();
        $maria = $this->person('María', '8095550141');
        $placed = $this->request($maria);

        $brief = $this->leadContext($this->caller, $maria, $placed['request_ref'])['call_brief'];

        $this->assertStringContainsString('transmite el motivo antes de cualquier otro tema', $brief);
        $this->assertStringContainsString('Los contactos anteriores son contexto', $brief);
    }

    public function testThePlacedCallSaysWhatHappensNext(): void
    {
        $result = $this->request($this->person('María', '8095550142'));

        $this->assertSame('placed', $result['status']);
        $this->assertStringContainsString("You can't follow the call", $result['message']);
        $this->assertStringContainsString(
            auth()->user()->fullName() . ' gets a notification with the outcome',
            $result['message']
        );
        $this->assertStringContainsString('requested_call_status', $result['message']);
    }

    public function testAnUnconfirmedCallSaysWhatHappensNext(): void
    {
        $this->runtime = 'silent';

        $result = $this->request($this->person('María', '8095550143'));

        $this->assertSame('unconfirmed', $result['status']);
        $this->assertStringContainsString("Don't ask for another call today.", $result['message']);
        $this->assertStringContainsString('requested_call_status', $result['message']);
    }

    public function testTheRequesterCanAskHowTheCallWent(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550144');
        $placed = $this->request($maria);
        $this->transcript(people: $maria, requestRef: $placed['request_ref'], summary: 'She will pay Friday.');

        $result = $this->statusTool()();

        $this->assertSame('success', $result['status']);
        $this->assertCount(1, $result['calls']);
        $call = $result['calls'][0];
        $this->assertSame($maria->getId(), $call['people_id']);
        $this->assertSame('answered', $call['status']);
        $this->assertFalse($call['under_way']);
        $this->assertSame('10:00', $call['requested_at']);
        $this->assertSame('10:00', $call['ended_at']);
        $this->assertStringContainsString('She will pay Friday.', $call['summary']);
        $this->assertSame('follow up on her quote', $call['reason']);
    }

    public function testACallStillUnderWayIsSaidToBe(): void
    {
        $this->request($this->person('María', '8095550145'));

        $result = $this->statusTool()();

        $this->assertSame('placed', $result['calls'][0]['status']);
        $this->assertTrue($result['calls'][0]['under_way']);
        $this->assertNull($result['calls'][0]['summary']);
        $this->assertStringContainsString('gets a notification with the outcome when it does', $result['message']);
    }

    public function testOnlyTheRequestersOwnCallsAreShown(): void
    {
        $member = $this->memberWhoMayRequestCalls();
        $this->request($this->person('María', '8095550146'), requester: $member);

        $this->assertSame([], $this->statusTool()()['calls']);
        $this->assertCount(1, $this->statusTool($member)()['calls']);
    }

    public function testOnlyTodaysCallsAreShown(): void
    {
        $this->request($this->person('María', '8095550147'));

        $this->travelTo(Carbon::parse('2026-12-09 10:00', new CallingHours($this->company)->timezone()));

        $this->assertSame([], $this->statusTool()()['calls']);
    }

    public function testThePeopleIdNarrowsTheAnswerAndNewestComesFirst(): void
    {
        $maria = $this->person('María', '8095550148');
        $juan = $this->person('Juan', '8095550149');
        $this->request($maria);
        $this->travel(5)->minutes();
        $this->request($juan);

        $all = $this->statusTool()()['calls'];
        $onlyMaria = $this->statusTool()($maria->getId())['calls'];

        $this->assertSame([$juan->getId(), $maria->getId()], array_column($all, 'people_id'));
        $this->assertSame([$maria->getId()], array_column($onlyMaria, 'people_id'));
    }

    public function testTheStatusNeedsAnIdentifiedPerson(): void
    {
        $this->request($this->person('María', '8095550150'));
        $tool = new RequestedCallStatusTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());

        $result = $tool();

        $this->assertSame('no_requester', $result['reason']);
        $this->assertArrayNotHasKey('calls', $result);
    }

    public function testTheStatusToolIsReadOnly(): void
    {
        $this->assertTrue(AgentTool::isReadOnly(RequestedCallStatusTool::class));
        $this->assertTrue(WorkerToolPolicy::permits('requested_call_status'));
    }

    public function testThePreviewDialsNothing(): void
    {
        $maria = $this->person('María', '8095550101');

        $result = $this->request($maria, confirmed: false);

        $this->assertSame('preview', $result['status']);
        $this->assertSame('+18095550101', $result['number']);
        $this->assertSame($this->caller->getId(), $result['agent']['agent_id']);
        $this->assertSame($maria->getId(), $result['person']['people_id']);
        Http::assertNothingSent();
    }

    public function testAConfirmedCallGoesOutWithTheBriefAndIsNotedOnThePerson(): void
    {
        $maria = $this->person('María', '8095550102');

        $result = $this->request($maria);

        $this->assertSame('placed', $result['status']);
        $this->assertSame('call_9', $result['call_id']);
        // Only the ids ride along: the runtime passes the context as one Twilio stream parameter.
        Http::assertSent(fn (Request $request): bool => $request['to'] === '+18095550102'
            && $request['run_spec']['agent_id'] === $this->caller->uuid
            && $request['idempotency_key'] === $result['request_ref']
            && $request['run_spec']['context'] === [
                'people_id' => (string) $maria->getId(),
                'request_ref' => $result['request_ref'],
            ]);

        $entry = new CallRequestLog($maria->fresh())->entries()[0];
        $this->assertSame($result['request_ref'], $entry['ref']);
        $this->assertSame(auth()->user()->getId(), $entry['requested_by']);
        $this->assertSame('placed', $entry['status']);
        $this->assertStringContainsString('follow up on her quote', $entry['call_brief']);
    }

    public function testTheCallingAgentGetsTheBriefWhenTheCallConnects(): void
    {
        $maria = $this->person('María', '8095550135');
        $placed = $this->request($maria);

        $context = $this->leadContext($this->caller, $maria, $placed['request_ref']);
        $otherAgent = $this->leadContext($this->callingAgent('Other agent'), $maria, $placed['request_ref']);

        $this->assertStringContainsString('follow up on her quote', $context['call_brief']);
        $this->assertSame('follow up on her quote', $context['call_context']['call_reason']);
        $this->assertSame($maria->getDisplayName(), $context['call_context']['customer_name']);
        $this->assertArrayNotHasKey('call_brief', $otherAgent);
    }

    public function testANumberTheyStoppedIsNotCalled(): void
    {
        $maria = $this->person('María', '8095550137');
        $maria->setPhoneOptOut('8095550137');

        $result = $this->request($maria);

        $this->assertSame('refused', $result['status']);
        $this->assertSame('no_number', $result['reason']);
        Http::assertNothingSent();
    }

    public function testAPersonIsCalledOnRequestOnceADay(): void
    {
        $maria = $this->person('María', '8095550103');
        $this->request($maria);

        $second = $this->request($maria);

        $this->assertSame('refused', $second['status']);
        $this->assertSame('already_called_today', $second['reason']);
        Http::assertSentCount(1);
    }

    public function testTheCompanyMayAllowMoreCallsADay(): void
    {
        $this->company->set(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value, 2);
        $maria = $this->person('María', '8095550131');
        $this->request($maria);

        $second = $this->request($maria);
        $third = $this->request($maria);

        $this->assertSame('placed', $second['status']);
        $this->assertSame('already_called_today', $third['reason']);
        $this->assertStringContainsString('2 times today', $third['message']);
        Http::assertSentCount(2);
    }

    public function testZeroLiftsTheDailyLimit(): void
    {
        $this->company->set(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value, '0');
        $maria = $this->person('María', '8095550132');

        foreach (range(1, 3) as $_) {
            $this->assertSame('placed', $this->request($maria)['status']);
        }
        Http::assertSentCount(3);
    }

    public function testAnUnreadableLimitKeepsOneCallADay(): void
    {
        $this->company->set(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value, 'many');
        $maria = $this->person('María', '8095550133');
        $this->request($maria);

        $this->assertSame('already_called_today', $this->request($maria)['reason']);
    }

    public function testAnUnansweredCallCanBeTriedAgainTheSameDay(): void
    {
        $maria = $this->person('María', '8095550114');
        $first = $this->request($maria);
        new CallRequestLog($maria)->update($first['request_ref'], [], status: 'no_answer');

        $second = $this->request($maria);

        $this->assertSame('placed', $second['status']);
        Http::assertSentCount(2);
    }

    public function testACallTheRuntimeRefusedLeavesNoEntry(): void
    {
        $this->runtime = 'refuses';
        $maria = $this->person('María', '8095550115');

        $result = $this->request($maria);

        $this->assertSame('runtime', $result['reason']);
        $this->assertSame([], new CallRequestLog($maria->fresh())->entries());
    }

    public function testARuntimeThatDoesntAnswerKeepsTheRequest(): void
    {
        $this->runtime = 'silent';
        $maria = $this->person('María', '8095550128');

        $result = $this->request($maria);
        $again = $this->request($maria);

        $this->assertSame('unconfirmed', $result['status']);
        $entry = new CallRequestLog($maria->fresh())->find($result['request_ref']);
        $this->assertSame(CallRequestLog::UNCONFIRMED, $entry['status']);
        $this->assertSame('already_called_today', $again['reason']);
    }

    public function testARequestThatDiedWhilePlacingDoesntBlockTheDay(): void
    {
        $maria = $this->person('María', '8095550129');
        new CallRequestLog($maria)->add([
            'ref' => 'call:stuck',
            'date' => '2026-12-08',
            'at' => now('UTC')->subMinutes(30)->toIso8601String(),
            'status' => CallRequestLog::PLACING,
        ]);

        $this->assertSame('placed', $this->request($maria)['status']);
    }

    public function testAnUnattendedTurnCantRequestACall(): void
    {
        $member = $this->memberWhoMayRequestCalls();
        $chat = $this->chatAgentFor($member);
        $chat->setUnattendedTurn(true);

        $maria = $this->person('María', '8095550130');

        $result = $chat->requestCallTool()('follow up', $maria->getId(), confirmed: true);

        $this->assertSame('no_requester', $result['reason']);
        Http::assertNothingSent();
    }

    public function testAnAttendedTurnRequestsForThePersonAtTheKeyboard(): void
    {
        $chat = $this->chatAgentFor($this->memberWhoMayRequestCalls());
        $maria = $this->person('María', '8095550131');

        $result = $chat->requestCallTool()('follow up', $maria->getId());

        $this->assertSame('preview', $result['status']);
    }

    public function testAPlanWorkerNeverGetsRequestCall(): void
    {
        $this->assertFalse(WorkerToolPolicy::permits('request_call'));
    }

    public function testCallingHoursCanRunPastMidnight(): void
    {
        $this->company->set(
            ConfigurationEnum::VOICE_CALLING_HOURS->value,
            ['days' => [2], 'opens' => '20:00', 'closes' => '02:00']
        );
        $timezone = new CallingHours($this->company)->timezone();

        $this->travelTo(Carbon::parse('2026-12-08 23:00', $timezone));
        $this->assertNull(new CallingHours($this->company)->refusal());
        $this->travelTo(Carbon::parse('2026-12-09 01:00', $timezone));
        $this->assertNull(new CallingHours($this->company)->refusal());
        $this->travelTo(Carbon::parse('2026-12-09 03:00', $timezone));
        $this->assertNotNull(new CallingHours($this->company)->refusal());
    }

    public function testTheCompanysAiUserCantAskForACall(): void
    {
        $this->company->set(ConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());

        try {
            $result = $this->request($this->person('María', '8095550116'));
        } finally {
            // Company settings are cached past the test's transaction.
            $this->company->del(ConfigurationEnum::AI_AGENT_USER_ID->value);
        }

        $this->assertSame('not_allowed', $result['reason']);
        Http::assertNothingSent();
    }

    public function testATurnRunByTheAgentItselfPlacesNothing(): void
    {
        $agent = $this->callingAgent('Email agent');
        $agent->user_id = auth()->user()->getId();
        $tool = new RequestCallTool();
        $tool->withContext(
            app: $this->testApp,
            company: $this->company,
            user: auth()->user(),
            agent: $agent,
        );
        $tool->forConversationHuman(auth()->user());

        $result = $tool('follow up', $this->person('María', '8095550117')->getId(), confirmed: true);

        $this->assertSame('no_requester', $result['reason']);
        Http::assertNothingSent();
    }

    public function testCallingHoursWithoutALeadingZeroWork(): void
    {
        $this->company->set(
            ConfigurationEnum::VOICE_CALLING_HOURS->value,
            ['days' => [2], 'opens' => '9:00', 'closes' => '18:00']
        );

        $this->assertNull(new CallingHours($this->company)->refusal());
    }

    public function testDoNotContactIsNeverCalled(): void
    {
        $maria = $this->person('María', '8095550104');
        $maria->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        $result = $this->request($maria);

        $this->assertSame('do_not_contact', $result['reason']);
        Http::assertNothingSent();
    }

    public function testNoCallsOutsideCallingHours(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 21:00', new CallingHours($this->company)->timezone()));

        $result = $this->request($this->person('María', '8095550105'));

        $this->assertSame('outside_hours', $result['reason']);
        Http::assertNothingSent();
    }

    public function testOutsideHoursSaysCallsOpenLaterToday(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 08:30', new CallingHours($this->company)->timezone()));

        $result = $this->request($this->person('María', '8095550120'));

        $this->assertSame('outside_hours', $result['reason']);
        $this->assertSame('2026-12-08 09:00', $result['opens_at']);
        $this->assertSame('today at 9:00 AM', $result['opens_at_spoken']);
        $this->assertStringContainsString('Calls open today at 9:00 AM.', $result['message']);
        $this->assertStringContainsString("Don't offer a voicemail", $result['message']);
        Http::assertNothingSent();
    }

    public function testOutsideHoursAfterClosingSaysTomorrow(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 21:00', new CallingHours($this->company)->timezone()));

        $result = $this->request($this->person('María', '8095550121'));

        $this->assertSame('2026-12-09 09:00', $result['opens_at']);
        $this->assertSame('tomorrow at 9:00 AM', $result['opens_at_spoken']);
    }

    public function testOutsideHoursSkipsADayWithoutCalls(): void
    {
        // Saturday evening; the default hours have no Sunday.
        $this->travelTo(Carbon::parse('2026-12-12 20:00', new CallingHours($this->company)->timezone()));

        $result = $this->request($this->person('María', '8095550122'));

        $this->assertSame('2026-12-14 09:00', $result['opens_at']);
        $this->assertSame('Monday at 9:00 AM', $result['opens_at_spoken']);
    }

    public function testOutsideBusinessHoursSaysTheNextOpening(): void
    {
        $this->company->set(CompaniesConfigurationEnum::WORKING_HOURS->value, [
            'Monday' => '09:00 - 17:00',
            'Tuesday' => '09:00 - 17:00',
            'Wednesday' => '09:00 - 17:00',
            'Thursday' => '09:00 - 17:00',
            'Friday' => '09:00 - 17:00',
            'Saturday' => 'Closed',
            'Sunday' => 'Closed',
        ]);

        try {
            // Friday after closing: next is Monday.
            $this->travelTo(Carbon::parse('2026-12-11 18:00', new CallingHours($this->company)->timezone()));
            $closed = new CallingHours($this->company)->closed();
        } finally {
            // Company settings are cached past the test's transaction.
            $this->company->del(CompaniesConfigurationEnum::WORKING_HOURS->value);
        }

        $this->assertNotNull($closed);
        $this->assertSame('2026-12-14 09:00', $closed['opens_at']);
        $this->assertSame('Monday at 9:00 AM', $closed['opens_at_spoken']);
        $this->assertStringStartsWith("It's outside the company's business hours", $closed['message']);
    }

    public function testTheCompanysCallingHoursWin(): void
    {
        $this->company->set(
            ConfigurationEnum::VOICE_CALLING_HOURS->value,
            ['days' => [1, 2, 3, 4, 5], 'opens' => '08:00', 'closes' => '22:00']
        );
        $this->travelTo(Carbon::parse('2026-12-08 21:00', new CallingHours($this->company)->timezone()));

        $result = $this->request($this->person('María', '8095550106'), confirmed: false);

        $this->assertSame('preview', $result['status']);
    }

    public function testSomeoneWithoutPermissionCantAskForACall(): void
    {
        $member = $this->nonAdminMember();

        $result = $this->request($this->person('María', '8095550107'), requester: $member);

        $this->assertSame('not_allowed', $result['reason']);
    }

    public function testTheAbilityLetsANonAdminAskForACall(): void
    {
        $member = $this->nonAdminMember();
        Bouncer::allow($member)->to(AgentAbilityEnum::REQUEST_VOICE_CALLS->value);

        $result = $this->request($this->person('María', '8095550108'), requester: $member, confirmed: false);

        $this->assertSame('preview', $result['status']);
    }

    public function testANamedAgentWinsOverTheDefault(): void
    {
        $other = $this->callingAgent('Other calling agent');

        $result = $this->request($this->person('María', '8095550109'), agentId: $other->getId(), confirmed: false);

        $this->assertSame($other->getId(), $result['agent']['agent_id']);
    }

    public function testTheRequestMayNameTheAgentByUuid(): void
    {
        $other = $this->callingAgent('Other calling agent');

        $result = $this->request($this->person('María', '8095550140'), agentId: $other->uuid, confirmed: false);

        $this->assertSame($other->getId(), $result['agent']['agent_id']);
    }

    public function testTheCallingAgentSettingMayHoldTheAgentsUuid(): void
    {
        $other = $this->callingAgent('Uuid calling agent');
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, $other->uuid);

        $result = $this->request($this->person('María', '8095550141'), confirmed: false);

        $this->assertSame('preview', $result['status']);
        $this->assertSame($other->getId(), $result['agent']['agent_id']);
    }

    public function testTheCallingAgentSettingMayStillHoldTheAgentsId(): void
    {
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, (string) $this->caller->getId());

        $result = $this->request($this->person('María', '8095550142'), confirmed: false);

        $this->assertSame($this->caller->getId(), $result['agent']['agent_id']);
    }

    public function testACallingAgentSettingThatIsNeitherIdNorUuidIsRefused(): void
    {
        // (int) of this is 1: it must never be read as agent 1.
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, '1a209eb-not-an-agent');

        $result = $this->request($this->person('María', '8095550143'));

        $this->assertSame('refused', $result['status']);
        $this->assertSame('invalid_calling_agent_setting', $result['reason']);
        $this->assertStringContainsString(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, $result['message']);
        Http::assertNothingSent();
    }

    public function testACallingAgentSettingNamingAnotherCompanysAgentIsRefused(): void
    {
        $elsewhere = Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId() + 100000)
            ->create(['is_active' => true]);
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, $elsewhere->uuid);

        $result = $this->request($this->person('María', '8095550144'));

        $this->assertSame('agent_not_found', $result['reason']);
        Http::assertNothingSent();
    }

    public function testAnAgentNotAllowedToPlaceRequestedCallsIsRefused(): void
    {
        $staffAssistant = Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['voice_config' => ['phone_number' => '+15312334855']]);

        $result = $this->request($this->person('María', '8095550110'), agentId: $staffAssistant->getId());

        $this->assertSame('agent_cannot_call', $result['reason']);
        Http::assertNothingSent();
    }

    public function testWithoutACallingAgentNothingIsSetUp(): void
    {
        $this->company->del(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value);

        $result = $this->request($this->person('María', '8095550111'));

        $this->assertSame('no_calling_agent', $result['reason']);
    }

    public function testThePersonMustBelongToTheCompany(): void
    {
        $result = new RequestCallAction(new CallRequest(
            requester: auth()->user(),
            app: $this->testApp,
            company: $this->company,
            reason: 'follow up',
            peopleId: 999999999,
        ))->execute();

        $this->assertSame('not_found', $result['reason']);
    }

    public function testThePersonAskingMustBeKnownToTheTool(): void
    {
        $tool = new RequestCallTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());

        $result = $tool('follow up', $this->person('María', '8095550112')->getId());

        $this->assertSame('no_requester', $result['reason']);
        Http::assertNothingSent();
    }

    public function testTheToolPreviewsForTheIdentifiedPerson(): void
    {
        $tool = new RequestCallTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());
        $tool->forConversationHuman(auth()->user());

        $result = $tool('follow up', $this->person('María', '8095550113')->getId());

        $this->assertSame('preview', $result['status']);
    }

    public function testAPaidInvoiceIsNotCalledAbout(): void
    {
        $subject = new InvoiceCallSubject($this->invoice(InvoiceDocumentStatusEnum::PAID, 0.0));

        $this->assertStringContainsString('already paid', (string) $subject->refusal());
    }

    public function testAnOpenInvoiceGivesTheBriefItsFacts(): void
    {
        $subject = new InvoiceCallSubject($this->invoice(InvoiceDocumentStatusEnum::SENT, 1250.5));

        $this->assertNull($subject->refusal());
        $facts = $subject->facts();
        $this->assertSame('INV-1042', $facts['invoice_number']);
        $this->assertSame('USD 1,250.50', $facts['balance_due']);
        $this->assertSame('2026-11-28', $facts['due_date']);
        $this->assertSame('10', $facts['days_overdue']);
        $this->assertSame(ConfigurationEnum::VOICE_COLLECTIONS_AGENT_ID, $subject->defaultAgentSetting());
    }

    public function testThePlacedCallCarriesWhatItsStatusReportNeeds(): void
    {
        $maria = $this->person('María', '8095550120');

        $result = $this->request($maria);

        Http::assertSent(fn (Request $request): bool => $request['run_spec']['context']['people_id']
            === (string) $maria->getId()
            && $request['run_spec']['context']['request_ref'] === $result['request_ref']
            && ! isset($request['callbacks']));
    }

    public function testTheTranscriptTellsTheRequesterHowTheCallWent(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550121');
        $placed = $this->request($maria);

        $this->transcript(
            people: $maria,
            requestRef: $placed['request_ref'],
            summary: '[voice outbound 2026-12-08 15:10 UTC, conversation] She will pay Friday.',
        );

        $entry = new CallRequestLog($maria->fresh())->find($placed['request_ref']);
        $this->assertSame('answered', $entry['status']);
        $this->assertStringContainsString('She will pay Friday.', $entry['summary']);
        Notification::assertSentTo(
            auth()->user(),
            RequestedCallOutcomeNotification::class,
            fn (RequestedCallOutcomeNotification $notification): bool => str_contains(
                $notification->getData()['message'],
                'She will pay Friday.'
            )
        );
    }

    public function testNoAnswerIsReportedFromTheCallStatus(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550122');
        $placed = $this->request($maria);

        $this->assertSame('recorded', $this->reportStatus($maria, $placed['request_ref'], 'failed', 'no-answer'));

        $this->assertSame('no_answer', new CallRequestLog($maria->fresh())->find($placed['request_ref'])['status']);
        Notification::assertSentToTimes(auth()->user(), RequestedCallOutcomeNotification::class, 1);
    }

    public function testAVoicemailIsAnnouncedOnceThoughBothStatusAndTranscriptArrive(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550123');
        $placed = $this->request($maria);

        $this->assertSame('ignored', $this->reportStatus($maria, $placed['request_ref'], 'answered_machine'));
        $this->transcript(
            people: $maria,
            requestRef: $placed['request_ref'],
            summary: '[voice outbound 2026-12-08 15:10 UTC, voicemail] Left a message.',
        );

        $entry = new CallRequestLog($maria->fresh())->find($placed['request_ref']);
        $this->assertSame('voicemail', $entry['status']);
        Notification::assertSentToTimes(auth()->user(), RequestedCallOutcomeNotification::class, 1);
    }

    public function testAMachineGuessDoesntHideAConversation(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550132');
        $placed = $this->request($maria);

        $this->assertSame('ignored', $this->reportStatus($maria, $placed['request_ref'], 'answered_machine'));
        $this->transcript(
            people: $maria,
            requestRef: $placed['request_ref'],
            summary: '[voice outbound 2026-12-08 15:10 UTC, conversation] She will pay Friday.',
        );

        $this->assertSame('answered', new CallRequestLog($maria->fresh())->find($placed['request_ref'])['status']);
        Notification::assertSentTo(
            auth()->user(),
            RequestedCallOutcomeNotification::class,
            fn (RequestedCallOutcomeNotification $notification): bool => str_contains(
                $notification->getData()['message'],
                'She will pay Friday.'
            )
        );
        Notification::assertSentToTimes(auth()->user(), RequestedCallOutcomeNotification::class, 1);
    }

    public function testALaterReportNeverChangesHowTheCallEnded(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550133');
        $placed = $this->request($maria);
        $this->transcript($maria, $placed['request_ref'], 'She will pay Friday.');

        $this->reportStatus($maria, $placed['request_ref'], 'failed', 'busy');

        $this->assertSame('answered', new CallRequestLog($maria->fresh())->find($placed['request_ref'])['status']);
        Notification::assertSentToTimes(auth()->user(), RequestedCallOutcomeNotification::class, 1);
    }

    public function testSomeoneWhoLeftTheCompanyIsNotTold(): void
    {
        Notification::fake();
        $member = $this->memberWhoMayRequestCalls();
        $maria = $this->person('María', '8095550134');
        $placed = $this->request($maria, requester: $member);
        $member->softDelete();

        $this->transcript($maria, $placed['request_ref'], 'She will pay Friday.');

        Notification::assertNothingSent();
    }

    public function testOnlyTheRuntimeMayReportAStatus(): void
    {
        $maria = $this->person('María', '8095550124');
        $placed = $this->request($maria);

        try {
            $this->reportStatus($maria, $placed['request_ref'], 'failed', 'busy', token: 'wrong');
            $this->fail('A status without the runtime token was taken.');
        } catch (AuthorizationException) {
        }

        $this->assertSame('placed', new CallRequestLog($maria->fresh())->find($placed['request_ref'])['status']);
    }

    public function testAStatusOnlyEndsTheRequestOfThePersonItNames(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550128');
        $placed = $this->request($maria);
        $ana = $this->person('Ana', '8095550129');

        $this->assertSame('not_found', $this->reportStatus($ana, $placed['request_ref'], 'failed', 'busy'));

        $this->assertSame('placed', new CallRequestLog($maria->fresh())->find($placed['request_ref'])['status']);
        Notification::assertNothingSent();
    }

    public function testAStatusThatArrivesWhileTheCallIsBeingPlacedIsKept(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550125');
        new CallRequestLog($maria)->add([
            'ref' => 'call:early',
            'date' => '2026-12-08',
            'at' => now('UTC')->toIso8601String(),
            'requested_by' => auth()->user()->getId(),
            'status' => CallRequestLog::PLACING,
        ]);

        $this->assertSame('recorded', $this->reportStatus($maria, 'call:early', 'failed', 'busy'));
        // What RequestCallAction does once the runtime answers: only while still placing.
        $moved = new CallRequestLog($maria->fresh())->update(
            'call:early',
            ['call_id' => 'call_9'],
            onlyIfStatus: CallRequestLog::PLACING,
            status: CallRequestLog::PLACED
        );

        $this->assertFalse($moved);
        $this->assertSame('busy', new CallRequestLog($maria->fresh())->find('call:early')['status']);
        Notification::assertSentToTimes(auth()->user(), RequestedCallOutcomeNotification::class, 1);
    }

    public function testTheRuntimesOutcomeWinsOverTheSummaryHeader(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550126');
        $placed = $this->request($maria);

        $this->transcript(
            people: $maria,
            requestRef: $placed['request_ref'],
            summary: 'Left a short message.',
            outcome: 'voicemail',
        );

        $this->assertSame('voicemail', new CallRequestLog($maria->fresh())->find($placed['request_ref'])['status']);
    }

    public function testAStatusForADeletedPersonChangesNothing(): void
    {
        Notification::fake();
        $maria = $this->person('María', '8095550127');
        $placed = $this->request($maria);
        $maria->softDelete();

        $this->assertSame('not_found', $this->reportStatus($maria, $placed['request_ref'], 'failed', 'no-answer'));

        Notification::assertNothingSent();
    }

    /**
     * What the runtime sends for the call's status (`recordRequestedCallStatus`).
     */
    private function statusTool(?Users $human = null): RequestedCallStatusTool
    {
        $tool = new RequestedCallStatusTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());
        $tool->forConversationHuman($human ?? auth()->user());

        return $tool;
    }

    private function reportStatus(
        People $people,
        string $requestRef,
        string $status,
        ?string $twilioStatus = null,
        string $token = 'runtime-token'
    ): string {
        request()->headers->set(VoiceAgentTwilioQuery::TOKEN_HEADER, $token);

        return new RequestedCallStatusMutation()->record(null, [
            'agent_uuid' => $this->caller->uuid,
            'people_id' => (string) $people->getId(),
            'request_ref' => $requestRef,
            'status' => $status,
            'twilio_status' => $twilioStatus,
        ])['status'];
    }

    private function transcript(
        People $people,
        string $requestRef,
        string $summary,
        ?string $outcome = null
    ): void {
        new RecordVoiceTranscriptAction(
            agent: $this->caller,
            phone: '+1' . substr((string) $people->getAllPhones()->first()->value, -10),
            callSid: 'CA' . uniqid(),
            turns: [['role' => 'customer', 'text' => 'Hello?'], ['role' => 'agent', 'text' => 'Hi María.']],
            direction: 'outbound',
            summary: $summary,
            peopleId: $people->getId(),
            requestRef: $requestRef,
            outcome: $outcome,
        )->execute();
    }

    /**
     * What the runtime reads when the call connects (`voiceAgentLeadContext`).
     *
     * @return array<string, mixed>
     */
    private function leadContext(
        Agent $agent,
        People $people,
        string $requestRef
    ): array {
        return new BuildVoiceAgentLeadContextAction(
            agent: $agent,
            phone: '+1' . substr((string) $people->getAllPhones()->first()->value, -10),
            peopleId: $people->getId(),
            requestRef: $requestRef,
        )->execute() ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function request(
        People $people,
        bool $confirmed = true,
        ?Users $requester = null,
        int|string|null $agentId = null,
    ): array {
        return new RequestCallAction(new CallRequest(
            requester: $requester ?? auth()->user(),
            app: $this->testApp,
            company: $this->company,
            reason: 'follow up on her quote',
            peopleId: $people->getId(),
            agentId: $agentId,
            confirmed: $confirmed,
        ))->execute();
    }

    private function callingAgent(string $name): Agent
    {
        return Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'name' => $name,
                'is_active' => true,
                'voice_config' => ['phone_number' => '+15312334854', 'requested_calls' => true, 'language' => 'en'],
            ]);
    }

    private function person(string $name, string $phone): People
    {
        return new CreatePeopleAction(new PeopleDto(
            app: $this->testApp,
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

    private function memberWhoMayRequestCalls(): Users
    {
        $member = $this->nonAdminMember();
        Bouncer::allow($member)->to(AgentAbilityEnum::REQUEST_VOICE_CALLS->value);

        return $member;
    }

    private function chatAgentFor(Users $member): RequestCallChatStub
    {
        $chat = new RequestCallChatStub();
        $chat->setConfiguration(agent: $this->callingAgent('Chat agent'), user: $member);

        return $chat;
    }

    private function nonAdminMember(): Users
    {
        $member = $this->createUser();
        $this->company->associateUser($member, StateEnums::YES->getValue(), $this->company->defaultBranch);
        $this->company->associateUserApp($member, $this->testApp, StateEnums::YES->getValue());
        Bouncer::scope()->to(RolesEnums::getScope($this->testApp));
        Bouncer::retract(RolesEnums::ADMIN->value)->from($member);
        Bouncer::retract(RolesEnums::OWNER->value)->from($member);
        Bouncer::refreshFor($member);

        return $member;
    }

    private function invoice(InvoiceDocumentStatusEnum $status, float $balance): Invoice
    {
        $invoice = new Invoice();
        $invoice->id = 1042;
        $invoice->invoice_number = 'INV-1042';
        $invoice->document_type = DocumentTypeEnum::INVOICE;
        $invoice->document_status = $status;
        $invoice->balance_due_native = $balance;
        $invoice->currency = 'USD';
        $invoice->due_date = Carbon::parse('2026-11-28');

        return $invoice;
    }
}

/**
 * A chat agent whose only tool is request_call, handed over by the same merge real agents use.
 */
final class RequestCallChatStub extends CapturingSystemUserAgentStub
{
    public function requestCallTool(): RequestCallTool
    {
        $tools = $this->mergeRegisteredTools(
            [new RequestCallTool()],
            agent: null,
            framework: CapabilityFrameworkEnum::NEURON,
        );

        return $tools[0];
    }
}
