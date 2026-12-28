<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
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
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\FindPeopleBulkTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\FindPersonTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\FindTeamMemberTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\RequestCallTool;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RequestCallAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallingHours;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

/**
 * A staff member can have a colleague called: find_team_member finds active members of the agent's
 * company, request_call(user_id) calls the phone on their profile through their contact record, and
 * contact searches mark the contacts that are a teammate.
 */
final class TeamMemberCallTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem', 'intelligence'];

    private Apps $testApp;
    private Companies $company;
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
        $caller = Agent::factory()
            ->withAppId($this->testApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'name' => 'Calling agent',
                'is_active' => true,
                'voice_config' => ['phone_number' => '+15312334854', 'requested_calls' => true, 'language' => 'en'],
            ]);
        $this->company->set(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value, $caller->getId());
        $this->company->del(ConfigurationEnum::VOICE_CALLING_HOURS->value);
        $this->company->del(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value);
        $this->company->del('work_hours');
        $this->company->del(ConfigurationEnum::AI_AGENT_USER_ID->value);
        // A surname no other user has, so name searches only see this test's members.
        $this->surname = 'Castrotest' . random_int(100000, 999999);

        $this->travelTo(Carbon::parse('2026-12-08 10:00', new CallingHours($this->company)->timezone()));
    }

    protected function tearDown(): void
    {
        $this->company->del(ConfigurationEnum::VOICE_CALLING_AGENT_ID->value);

        parent::tearDown();
    }

    public function testFindTeamMemberReturnsOnlyActiveMembersOfTheCompany(): void
    {
        $max = $this->member('Max', '+18095550201');
        $this->member('Max', '+18095550202', company: $this->otherCompany());
        $inactive = $this->member('Max', '+18095550203');
        UsersAssociatedApps::query()
            ->where('users_id', $inactive->getId())
            ->where('companies_id', $this->company->getId())
            ->where('apps_id', $this->testApp->getId())
            ->update(['is_active' => 0]);

        $result = $this->findTeamMemberTool()('max ' . strtolower($this->surname));

        $this->assertSame('success', $result['status']);
        $this->assertSame([[
            'user_id' => $max->getId(),
            'name' => 'Max ' . $this->surname,
            'email' => $max->email,
            'phone' => '+18095550201',
            'has_phone' => true,
        ]], $result['members']);
    }

    public function testFindTeamMemberSaysWhenAMemberHasNoPhone(): void
    {
        $this->member('Max', null);

        $result = $this->findTeamMemberTool()($this->surname);

        $this->assertNull($result['members'][0]['phone']);
        $this->assertFalse($result['members'][0]['has_phone']);
    }

    public function testFindTeamMemberNeedsAnIdentifiedPerson(): void
    {
        $this->member('Max', '+18095550204');
        $tool = new FindTeamMemberTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());

        $result = $tool($this->surname);

        $this->assertSame('no_requester', $result['reason']);
        $this->assertArrayNotHasKey('members', $result);
    }

    public function testFindTeamMemberIsReadOnly(): void
    {
        $this->assertTrue(AgentTool::isReadOnly(FindTeamMemberTool::class));
    }

    public function testAColleagueIsCalledThroughTheContactWithTheirEmail(): void
    {
        $max = $this->member('Max', '+18095550211');
        // An older number on the contact: the profile's phone is the one called.
        $contact = $this->contact('Max', [
            [$max->email, ContactTypeEnum::EMAIL],
            ['+18095550299', ContactTypeEnum::CELLPHONE],
        ]);

        $result = $this->request(userId: $max->getId());

        $this->assertSame('preview', $result['status']);
        $this->assertSame($contact->getId(), $result['person']['people_id']);
        $this->assertTrue($result['person']['team_member']);
        $this->assertSame($max->getId(), $result['person']['user_id']);
        $this->assertSame('+18095550211', $result['number']);
        Http::assertNothingSent();
    }

    public function testAColleagueIsCalledThroughTheContactWithTheirPhone(): void
    {
        $max = $this->member('Max', '+1 (809) 555-0212');
        $contact = $this->contact('Max', [['8095550212', ContactTypeEnum::CELLPHONE]]);

        $result = $this->request(userId: $max->getId());

        $this->assertSame($contact->getId(), $result['person']['people_id']);
        $this->assertSame('+18095550212', $result['number']);
    }

    public function testAColleagueWithoutAContactGetsOneFromTheirProfileOnce(): void
    {
        $max = $this->member('Max', '+18095550213');

        $first = $this->request(userId: $max->getId());
        $second = $this->request(userId: $max->getId());

        $this->assertSame('preview', $first['status']);
        $this->assertSame($first['person']['people_id'], $second['person']['people_id']);
        $created = People::getById($first['person']['people_id']);
        $this->assertSame('Max', $created->firstname);
        $this->assertSame($this->surname, $created->lastname);
        $this->assertSame($this->company->getId(), (int) $created->companies_id);
        $byEmail = PeoplesRepository::getByEmail($max->email, $this->company, $this->testApp);
        $this->assertSame($created->getId(), $byEmail?->getId());
        $this->assertSame('+18095550213', $first['number']);
    }

    public function testAConfirmedCallToAColleagueGoesToTheirProfilePhone(): void
    {
        $max = $this->member('Max', '+18095550214');

        $result = $this->request(userId: $max->getId(), confirmed: true);

        $this->assertSame('placed', $result['status']);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/outbound')
            && $request['to'] === '+18095550214');
    }

    public function testSomeoneWhoIsNotAMemberIsNotCalled(): void
    {
        $elsewhere = $this->member('Max', '+18095550215', company: $this->otherCompany());

        $result = $this->request(userId: $elsewhere->getId());

        $this->assertSame('not_a_team_member', $result['reason']);
        $this->assertNull(PeoplesRepository::getByEmail($elsewhere->email, $this->company, $this->testApp));
    }

    public function testAColleagueWithoutAPhoneOnTheirProfileIsNotCalled(): void
    {
        $max = $this->member('Max', null);

        $result = $this->request(userId: $max->getId());

        $this->assertSame('no_number', $result['reason']);
        $this->assertNull(PeoplesRepository::getByEmail($max->email, $this->company, $this->testApp));
    }

    public function testAContactAndAColleagueAtOnceAreRefused(): void
    {
        $max = $this->member('Max', '+18095550216');
        $contact = $this->contact('María', [['+18095550217', ContactTypeEnum::CELLPHONE]]);

        $result = $this->request(userId: $max->getId(), peopleId: $contact->getId());

        $this->assertSame('one_person', $result['reason']);
    }

    public function testTheToolTakesAUserId(): void
    {
        $max = $this->member('Max', '+18095550218');
        $tool = new RequestCallTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());
        $tool->forConversationHuman(auth()->user());

        $result = $tool('ask him to call me back', user_id: $max->getId());

        $this->assertSame('preview', $result['status']);
        $this->assertTrue($result['person']['team_member']);
    }

    public function testTheRequestCallDescriptionMakesThePreviewTheOnlyConfirmation(): void
    {
        $tool = new RequestCallTool();
        $description = (string) $tool->getDescription();

        $this->assertStringContainsString('Call it right away, without confirmed', $description);
        $this->assertStringContainsString("don't ask the person before calling it", $description);
        $this->assertStringContainsString('That preview is the only confirmation question', $description);
        $this->assertStringContainsString('pass confirmed: true only after they say yes to it', $description);
        $this->assertStringContainsString('For a colleague, pass the user_id from find_team_member instead.', $description);
        $this->assertContains('user_id', array_map(fn ($property) => $property->getName(), $tool->getProperties()));
    }

    public function testContactSearchesMarkTeammates(): void
    {
        $max = $this->member('Max', '+18095550221');
        $byEmail = $this->contact('Max', [[$max->email, ContactTypeEnum::EMAIL]]);
        $byPhone = $this->contact('Max', [['809-555-0221', ContactTypeEnum::PHONE]]);
        $customer = $this->contact('Max', [['max-customer-' . $this->surname . '@example.com', ContactTypeEnum::EMAIL]]);

        $found = new FindPersonTool()->withContext($this->testApp, $this->company, auth()->user());
        $people = collect($found($this->surname)['people'])->keyBy('person_id');

        $this->assertTrue($people[$byEmail->getId()]['team_member']);
        $this->assertTrue($people[$byPhone->getId()]['team_member']);
        $this->assertArrayNotHasKey('team_member', $people[$customer->getId()]);

        $bulk = new FindPeopleBulkTool()->withContext($this->testApp, $this->company, auth()->user());
        $results = $bulk(names: $max->email . ',max-customer-' . $this->surname . '@example.com')['results'];

        $this->assertTrue($results[0]['matches'][0]['team_member']);
        $this->assertArrayNotHasKey('team_member', $results[1]['matches'][0]);
    }

    public function testAnotherCompanysMemberIsNotATeammate(): void
    {
        $elsewhere = $this->member('Max', '+18095550222', company: $this->otherCompany());
        $contact = $this->contact('Max', [[$elsewhere->email, ContactTypeEnum::EMAIL]]);

        $found = new FindPersonTool()->withContext($this->testApp, $this->company, auth()->user());
        $people = collect($found($this->surname)['people'])->keyBy('person_id');

        $this->assertArrayNotHasKey('team_member', $people[$contact->getId()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function request(?int $userId = null, ?int $peopleId = null, bool $confirmed = false): array
    {
        return new RequestCallAction(new CallRequest(
            requester: auth()->user(),
            app: $this->testApp,
            company: $this->company,
            reason: 'ask him to call me back',
            peopleId: $peopleId,
            confirmed: $confirmed,
            userId: $userId,
        ))->execute();
    }

    private function findTeamMemberTool(): FindTeamMemberTool
    {
        $tool = new FindTeamMemberTool();
        $tool->withContext($this->testApp, $this->company, auth()->user());
        $tool->forConversationHuman(auth()->user());

        return $tool;
    }

    private function member(string $firstname, ?string $phone, ?Companies $company = null): Users
    {
        $company ??= $this->company;
        $user = $this->createUser();
        $user->firstname = $firstname;
        $user->lastname = $this->surname;
        $user->cell_phone_number = $phone;
        $user->phone_number = null;
        $user->saveQuietly();
        $company->associateUser($user, StateEnums::YES->getValue(), $company->defaultBranch);
        $company->associateUserApp($user, $this->testApp, StateEnums::YES->getValue());

        return $user;
    }

    private function otherCompany(): Companies
    {
        $company = Companies::factory()->create(['users_id' => Auth::id(), 'is_active' => 1]);
        $company->associateApp($this->testApp);

        return $company;
    }

    /**
     * @param list<array{0: string, 1: ContactTypeEnum}> $contacts
     */
    private function contact(string $firstname, array $contacts): People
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
