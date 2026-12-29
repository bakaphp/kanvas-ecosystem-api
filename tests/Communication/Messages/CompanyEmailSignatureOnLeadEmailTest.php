<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Notifications\Support\CompanyEmailSignature;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Users\Actions\AssignCompanyAction;
use Kanvas\Users\Models\Users;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A company that keeps the `email_signature` map signs every lead email with the lot its lead is
 * tagged with: the person who wrote it, the person an assistant writes for ("like me"), or the
 * company's agents ("like you" and the customer-facing agent itself).
 *
 * Serial: the map is a company setting, which every paratest process reads.
 */
#[Group('serial')]
final class CompanyEmailSignatureOnLeadEmailTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'intelligence'];

    private const string CUSTOMER = 'prospect@example.com';

    private const array LOTS = [
        'default' => ['name' => 'Example Auto Group'],
        'toyota' => ['name' => 'Example Toyota', 'phone' => '2075550111', 'website' => 'exampletoyota.com'],
        'select' => ['name' => 'Example Select', 'phone' => '2075550122', 'website' => 'exampleselect.com'],
    ];

    /** The user who writes the company's agent messages, and so the one who signs them. */
    private const string AGENT_USER_SETTING = IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value;

    private Companies $company;

    private mixed $agentUserBefore = null;

    /** @var list<Users> */
    private array $signers = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'sync']);
        Notification::fake();

        $this->company = auth()->user()->getCurrentCompany();
        $this->company->set(CompanyEmailSignature::SETTING, self::LOTS);
        $this->agentUserBefore = $this->company->get(self::AGENT_USER_SETTING);
        $this->company->del(self::AGENT_USER_SETTING);
        auth()->user()->set(CompanyEmailSignature::TITLE_SETTING, 'Internet Sales');
        // A person's own phone comes before the lot's: without one, the lot's is what these tests read.
        auth()->user()->forceFill(['phone_number' => null])->saveQuietly();
    }

    /**
     * Settings outlive the test transaction (Redis and the ecosystem connection).
     */
    protected function tearDown(): void
    {
        $this->company->del(CompanyEmailSignature::SETTING);
        $this->company->del(self::AGENT_USER_SETTING);

        if ($this->agentUserBefore !== null) {
            $this->company->set(self::AGENT_USER_SETTING, $this->agentUserBefore);
        }

        auth()->user()->del(CompanyEmailSignature::TITLE_SETTING);
        auth()->user()->del(UserEmailSignature::SETTING);
        // The test user is shared by the whole run: its row rolls back, the instance in memory does not.
        auth()->user()->forceFill(['phone_number' => null])->syncOriginalAttribute('phone_number');

        foreach ($this->signers as $signer) {
            $signer->del(CompanyEmailSignature::TITLE_SETTING);
        }

        parent::tearDown();
    }

    public function testAnEmailAPersonWroteClosesWithTheLotOfTheLeadWithoutATypedSignature(): void
    {
        new SendMessageToLeadAction($this->lead('toyota'))
            ->sentByUser(auth()->user())
            ->execute(channel: 'email', message: 'Hello', signature: false);

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString(e(auth()->user()->fullName()), $signature);
        $this->assertStringContainsString('Internet Sales', $signature);
        $this->assertStringContainsString('Example Toyota', $signature);
        $this->assertStringContainsString('207-555-0111', $signature);
        $this->assertStringNotContainsString('Example Select', $signature);
    }

    public function testAPersonWithTheirOwnPhoneShowsItInsteadOfTheLots(): void
    {
        auth()->user()->forceFill(['phone_number' => '2075550199'])->saveQuietly();

        new SendMessageToLeadAction($this->lead('toyota'))
            ->sentByUser(auth()->user())
            ->execute(channel: 'email', message: 'Hello', signature: false);

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Example Toyota', $signature);
        $this->assertStringContainsString('207-555-0199', $signature);
        $this->assertStringNotContainsString('207-555-0111', $signature);
    }

    public function testTheBuiltSignatureReplacesTheOneThePersonTyped(): void
    {
        auth()->user()->set(UserEmailSignature::SETTING, ['append' => true, 'text' => "Typed Name\nTyped Title"]);

        new SendMessageToLeadAction($this->lead('select'))
            ->sentByUser(auth()->user())
            ->execute(channel: 'email', message: 'Hello', signature: false);

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Example Select', $signature);
        $this->assertStringNotContainsString('Typed Title', $signature);
    }

    public function testALeadWithNoLotTagListsEveryLotUnderTheDefault(): void
    {
        new SendMessageToLeadAction($this->lead())
            ->sentByUser(auth()->user())
            ->execute(channel: 'email', message: 'Hello', signature: false);

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Example Auto Group', $signature);
        $this->assertStringContainsString('207-555-0111', $signature);
        $this->assertStringContainsString('207-555-0122', $signature);
    }

    public function testAnAssistantWritingAsThePersonSignsAsThemForTheLot(): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner()->getId());

        new SendMessageToLeadAction($this->lead('toyota'))
            ->withSignatureOwner(auth()->user())
            ->withAgentSignature(false)
            ->execute(
                channel: 'email',
                message: 'Hello',
                fromAgent: $this->agent(internal: true, signs: true),
            );

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString(e(auth()->user()->fullName()), $signature);
        $this->assertStringContainsString('Example Toyota', $signature);
        $this->assertStringNotContainsString('Sally', $signature);
    }

    public function testAnAssistantWritingAsTheBusinessSignsAsTheCompanysAgentSigner(): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner()->getId());

        new SendMessageToLeadAction($this->lead('toyota'))
            ->withSignatureOwner(null)
            ->withAgentSignature()
            ->execute(
                channel: 'email',
                message: 'Hello',
                fromAgent: $this->agent(internal: true, signs: true),
            );

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Sally', $signature);
        $this->assertStringContainsString('Sales Assistant', $signature);
        $this->assertStringContainsString('Example Toyota', $signature);
        $this->assertStringNotContainsString(auth()->user()->fullName(), $signature);
    }

    public function testTheCustomerFacingAgentSignsAsTheCompanysAgentSigner(): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner()->getId());

        new SendMessageToLeadAction($this->lead('select'))->execute(
            channel: 'email',
            message: 'Hello',
            fromAgent: $this->agent(internal: false, signs: false),
        );

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Sally', $signature);
        $this->assertStringContainsString('Example Select', $signature);
    }

    public function testTheAgentSignsFromTheCompanysOwnDataWhereThereIsNoMap(): void
    {
        $this->company->del(CompanyEmailSignature::SETTING);
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner()->getId());

        new SendMessageToLeadAction($this->lead('select'))->execute(
            channel: 'email',
            message: 'Hello',
            fromAgent: $this->agent(internal: false, signs: false),
        );

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Sally', $signature);
        $this->assertStringContainsString($this->company->name, $signature);
        $this->assertStringNotContainsString('Example Select', $signature);
    }

    #[DataProvider('agentUsersThatCannotSign')]
    public function testAnAgentUserThatNoLongerExistsLeavesTheTemplatesOwnSignOff(mixed $agentUser): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $agentUser);

        new SendMessageToLeadAction($this->lead('toyota'))->execute(
            channel: 'email',
            message: 'Hello',
            fromAgent: $this->agent(internal: false, signs: false),
        );

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getData()['signature'] === true
                && ! isset($notification->getData()['user_signature'])
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function agentUsersThatCannotSign(): array
    {
        return [
            'a user that was removed' => [999999999],
            'not a user id' => ['abc'],
            'zero' => [0],
        ];
    }

    public function testAnEmailToThePersonWrittenAsTheBusinessSignsAsTheAgentSignerForTheirLeadsLot(): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner()->getId());
        $lead = $this->lead('select');

        new SendEmailToPeopleAction($lead->people)->execute(
            to: self::CUSTOMER,
            message: 'Hello',
            fromAgent: $this->agent(internal: true, signs: true),
            agentSignature: true,
        );

        $signature = $this->sentSignature(templateSignOff: false);

        $this->assertStringContainsString('Sally', $signature);
        $this->assertStringContainsString('Example Select', $signature);
    }

    public function testAnEmailToThePersonWrittenAsTheBusinessStaysUnsignedWithNoAgentSigner(): void
    {
        new SendEmailToPeopleAction($this->lead('select')->people)->execute(
            to: self::CUSTOMER,
            message: 'Hello',
            fromAgent: $this->agent(internal: true, signs: true),
            agentSignature: true,
        );

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getData()['signature'] === false
                && ! isset($notification->getData()['user_signature'])
        );
    }

    public function testAnAgentSignerFromOutsideTheCompanyNeverSigns(): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner(member: false)->getId());

        new SendMessageToLeadAction($this->lead('toyota'))->execute(
            channel: 'email',
            message: 'Hello',
            fromAgent: $this->agent(internal: false, signs: false),
        );

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getData()['signature'] === true
                && ! isset($notification->getData()['user_signature'])
        );
    }

    public function testWithNoAgentSignerTheAgentsKeepTheTemplatesOwnSignOff(): void
    {
        new SendMessageToLeadAction($this->lead('toyota'))->execute(
            channel: 'email',
            message: 'Hello',
            fromAgent: $this->agent(internal: false, signs: false),
        );

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getData()['signature'] === true
                && ! isset($notification->getData()['user_signature'])
        );
    }

    public function testAnAssistantWithoutTheGrantStillSendsNoSignatureWhenWritingAsThePerson(): void
    {
        $this->company->set(self::AGENT_USER_SETTING, $this->agentSigner()->getId());

        new SendMessageToLeadAction($this->lead('toyota'))
            ->withSignatureOwner(auth()->user())
            ->withAgentSignature(false)
            ->execute(
                channel: 'email',
                message: 'Hello',
                fromAgent: $this->agent(internal: true, signs: false),
            );

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getData()['signature'] === false
                && ! isset($notification->getData()['user_signature'])
        );
    }

    private function sentSignature(bool $templateSignOff): string
    {
        $signature = null;

        Notification::assertSentOnDemand(
            Blank::class,
            function (Blank $notification) use (&$signature, $templateSignOff): bool {
                $data = $notification->getData();
                $signature = $data['user_signature'] ?? null;

                return $data['signature'] === $templateSignOff;
            }
        );

        $this->assertIsString($signature);
        $this->assertStringContainsString(UserEmailSignature::MARKER, $signature);

        return $signature;
    }

    private function agentSigner(bool $member = true): Users
    {
        $app = app(Apps::class);
        $sally = Users::factory()->create(['firstname' => 'Sally', 'lastname' => '']);
        $sally->set(CompanyEmailSignature::TITLE_SETTING, 'Sales Assistant');
        $this->signers[] = $sally;

        if ($member) {
            new AssignCompanyAction(
                $sally,
                $this->company->branch ?? $this->company->branches()->first(),
                RolesRepository::getByNameFromCompany(RolesEnums::USER->value, $this->company, $app),
                $app
            )->execute();
        }

        return $sally;
    }

    private function agent(bool $internal, bool $signs): Agent
    {
        $agent = Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company->getId())
            ->create(['user_id' => auth()->user()->getId()]);

        $partial = Mockery::mock($agent)->makePartial();
        $partial->shouldReceive('conversesWithUser')->andReturn($internal);
        $partial->shouldReceive('signsEmailsAsOwner')->andReturn($signs);

        return $partial;
    }

    private function lead(?string $lotTag = null): Lead
    {
        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company->getId())
            ->create();

        $lead->people->contacts()
            ->whereIn('contacts_types_id', [
                ContactTypeEnum::PRIMARY_EMAIL->value,
                ContactTypeEnum::EMAIL->value,
                ContactTypeEnum::SECONDARY_EMAIL->value,
            ])
            ->delete();
        $lead->people->addEmail(self::CUSTOMER);

        if ($lotTag !== null) {
            $lead->addTag('other-tag');
            $lead->addTag($lotTag);
        }

        return $lead;
    }
}
