<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use App\GraphQL\Intelligence\Queries\Agent\VoiceAgentLeadContextQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

/**
 * A company user calling an agent that recognizes staff by phone is a colleague, not a customer:
 * the call opens with their context, and leaves no contact, lead or transcript behind.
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

    public function testAStaffMembersCallIsNotFiled(): void
    {
        $this->member($this->phone);

        $result = new RecordVoiceTranscriptAction(
            agent: $this->agent,
            phone: $this->phone,
            callSid: 'CA' . bin2hex(random_bytes(16)),
            turns: [
                ['role' => 'customer', 'text' => 'Please call Max for me.'],
                ['role' => 'agent', 'text' => 'Calling him now.'],
            ],
            direction: 'inbound',
            summary: '[voice inbound 2026-12-10 20:27 UTC, conversation] Asked to call Max.',
        )->execute();

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('staff_caller', $result['reason']);
        $this->assertNull($this->contact());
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
