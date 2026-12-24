<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Movipass;

use App\GraphQL\Ecosystem\Mutations\Companies\CorporateApplicationMutation;
use Bouncer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\CorporateApplications\Actions\ApproveCorporateApplicationAction;
use Kanvas\Companies\CorporateApplications\Actions\RejectCorporateApplicationAction;
use Kanvas\Companies\CorporateApplications\Enums\CorporateApplicationEmailEnum as Email;
use Kanvas\Companies\CorporateApplications\Enums\CorporateApplicationFieldEnum as Field;
use Kanvas\Companies\CorporateApplications\Enums\CorporateApplicationStatusEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Movipass\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadReceiver;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Users\Jobs\OnBoardingJob;
use Kanvas\Users\Models\UsersInvite;
use Tests\TestCase;

final class CorporateApplicationApprovalTest extends TestCase
{
    private Apps $kanvasApp;
    private LeadReceiver $receiver;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('GITHUB_ACTIONS')) {
            $this->markTestSkipped('Movipass corporate workflow tests are skipped in CI');
        }

        $this->kanvasApp = app(Apps::class);
        $this->receiver = $this->createReceiver();
        Bouncer::scope()->to(RolesEnums::getScope($this->kanvasApp, Auth::user()->getCurrentCompany()));
    }

    public function testApproveCreatesCorporateCompanyAndInvite(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();

        $result = new ApproveCorporateApplicationAction($lead, $this->kanvasApp, Auth::user())->execute();

        $this->assertEquals(CorporateApplicationStatusEnum::APPROVED->value, $result['status']);
        $this->assertTrue($result['applicant_notified']);

        $company = Companies::find($result['company_id']);
        $this->assertNotNull($company);
        $this->assertTrue((bool) $company->get('is_corporate'));
        $this->assertEquals($lead->get('rnc'), $company->get('rnc'));

        $invite = UsersInvite::where('invite_hash', $result['invite_hash'])->first();
        $this->assertNotNull($invite);
        $this->assertEquals($company->getId(), $invite->companies_id);
        $this->assertTrue((bool) $invite->get('is_corporate'));

        $fresh = $lead->fresh();
        $this->assertEquals(
            CorporateApplicationStatusEnum::APPROVED->value,
            $fresh->get(Field::STATUS->value)
        );
        $this->assertEquals(
            (string) Auth::user()->getId(),
            (string) $fresh->get(Field::REVIEWED_BY->value)
        );
        $this->assertNotEmpty($fresh->get(Field::REVIEWED_AT->value));

        Notification::assertSentOnDemand(Blank::class);
    }

    public function testApproveProvisionsTheNewCompanyDefaults(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();
        Bus::fake([OnBoardingJob::class]);

        $result = new ApproveCorporateApplicationAction($lead, $this->kanvasApp, Auth::user())->execute();

        $company = Companies::find($result['company_id']);

        Bus::assertDispatched(
            OnBoardingJob::class,
            fn (OnBoardingJob $job): bool => $job->branch->companies_id === $company->getId()
                && $job->app->getId() === $this->kanvasApp->getId()
        );
    }

    public function testApproveRefusesAnApplicationMissingAReceiverRequiredField(): void
    {
        $this->receiver->set(Field::RECEIVER_REQUIRED_KEY, ['legal_name', 'rnc', 'fleet_size']);
        $lead = $this->makePendingApplication();
        Notification::fake();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Cannot approve: missing fleet_size');

        new ApproveCorporateApplicationAction($lead, $this->kanvasApp, Auth::user())->execute();
    }

    public function testApproveFallsBackToTheLeadEmailWhenContactEmailIsNotAField(): void
    {
        $lead = $this->makePendingApplication();
        $lead->del('contact_email');
        Notification::fake();

        $result = new ApproveCorporateApplicationAction($lead->fresh(), $this->kanvasApp, Auth::user())->execute();

        $invite = UsersInvite::where('invite_hash', $result['invite_hash'])->firstOrFail();
        $this->assertEquals($lead->email, $invite->email);
        $this->assertEquals($lead->email, $invite->get('contact_email'));
    }

    public function testApproveInvitesWithTheAdminRoleByDefault(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();

        $result = new ApproveCorporateApplicationAction($lead, $this->kanvasApp)->execute();

        $invite = UsersInvite::where('invite_hash', $result['invite_hash'])->firstOrFail();
        $this->assertSame(
            RolesRepository::getByNameFromApp(RolesEnums::ADMIN->value, $this->kanvasApp)->id,
            (int) $invite->role_id
        );
    }

    public function testApproveInvitesWithTheRoleConfiguredOnTheReceiver(): void
    {
        $this->receiver->set(Field::RECEIVER_INVITE_ROLE_KEY, RolesEnums::USER->value);
        $lead = $this->makePendingApplication();
        Notification::fake();

        $result = new ApproveCorporateApplicationAction($lead, $this->kanvasApp)->execute();

        $invite = UsersInvite::where('invite_hash', $result['invite_hash'])->firstOrFail();
        $this->assertSame(
            RolesRepository::getByNameFromApp(RolesEnums::USER->value, $this->kanvasApp)->id,
            (int) $invite->role_id
        );
    }

    public function testApproveRefusesAnUnknownReceiverRoleBeforeCreatingTheCompany(): void
    {
        $this->receiver->set(Field::RECEIVER_INVITE_ROLE_KEY, 'role-that-does-not-exist');
        $lead = $this->makePendingApplication();
        Notification::fake();

        try {
            new ApproveCorporateApplicationAction($lead, $this->kanvasApp)->execute();
            $this->fail('Approval should refuse an unknown role');
        } catch (ValidationException $e) {
            $this->assertSame('Cannot approve: role role-that-does-not-exist does not exist in this app', $e->getMessage());
        }

        $this->assertEmpty($lead->fresh()->get(Field::COMPANY_ID->value));
    }

    public function testApproveIsIdempotent(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();

        $first = new ApproveCorporateApplicationAction($lead, $this->kanvasApp)->execute();
        $second = new ApproveCorporateApplicationAction($lead->fresh(), $this->kanvasApp)->execute();

        $this->assertEquals($first['company_id'], $second['company_id']);
        $this->assertEquals($first['invite_hash'], $second['invite_hash']);
        $this->assertEquals(1, UsersInvite::where('invite_hash', $first['invite_hash'])->count());
    }

    public function testRejectRecordsReasonAndCreatesNothing(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();

        $result = new RejectCorporateApplicationAction(
            $lead,
            $this->kanvasApp,
            'RNC no existe en DGII',
            Auth::user()
        )->execute();

        $this->assertEquals(CorporateApplicationStatusEnum::REJECTED->value, $result['status']);
        $this->assertEquals('RNC no existe en DGII', $result['reason']);
        $this->assertTrue($result['applicant_notified']);

        $fresh = $lead->fresh();
        $this->assertEquals(
            CorporateApplicationStatusEnum::REJECTED->value,
            $fresh->get(Field::STATUS->value)
        );
        $this->assertEquals('RNC no existe en DGII', $fresh->get(Field::STATUS_REASON->value));
        $this->assertNull($fresh->get(Field::COMPANY_ID->value));

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getTemplateName() === Email::REJECTED->defaultTemplate()
        );
    }

    public function testTheReceiverTemplateWinsOverTheAppTemplate(): void
    {
        $this->kanvasApp->set(ConfigurationEnum::CORPORATE_REJECTED_TEMPLATE->value, 'corporate-rejected-custom');
        $this->receiver->set(Email::REJECTED->receiverKey(), 'parking-rejected');

        try {
            $lead = $this->makePendingApplication();
            Notification::fake();

            new RejectCorporateApplicationAction($lead, $this->kanvasApp, 'Fotos ilegibles')->execute();

            Notification::assertSentOnDemand(
                Blank::class,
                fn (Blank $notification): bool => $notification->getTemplateName() === 'parking-rejected'
            );
        } finally {
            $this->kanvasApp->del(ConfigurationEnum::CORPORATE_REJECTED_TEMPLATE->value);
        }
    }

    public function testApproveSendsTheWelcomeTemplateOfTheReceiver(): void
    {
        $this->receiver->set(Email::WELCOME->receiverKey(), 'parking-welcome');
        $lead = $this->makePendingApplication();
        Notification::fake();

        new ApproveCorporateApplicationAction($lead, $this->kanvasApp)->execute();

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getTemplateName() === 'parking-welcome'
        );
    }

    public function testRejectUsesTheAppTemplateWhenConfigured(): void
    {
        $this->kanvasApp->set(ConfigurationEnum::CORPORATE_REJECTED_TEMPLATE->value, 'corporate-rejected-custom');

        try {
            $lead = $this->makePendingApplication();
            Notification::fake();

            $result = new RejectCorporateApplicationAction($lead, $this->kanvasApp, 'Datos de contacto no verificables')->execute();

            $this->assertTrue($result['applicant_notified']);
            Notification::assertSentOnDemand(
                Blank::class,
                fn (Blank $notification): bool => $notification->getTemplateName() === 'corporate-rejected-custom'
            );
        } finally {
            $this->kanvasApp->del(ConfigurationEnum::CORPORATE_REJECTED_TEMPLATE->value);
        }
    }

    public function testRejectWithoutApplicantEmailRecordsButCannotNotify(): void
    {
        $lead = $this->makePendingApplication();
        $lead->email = '';
        $lead->saveQuietly();
        Notification::fake();

        $result = new RejectCorporateApplicationAction($lead->fresh(), $this->kanvasApp, 'Sin correo')->execute();

        $this->assertEquals(CorporateApplicationStatusEnum::REJECTED->value, $result['status']);
        $this->assertFalse($result['applicant_notified']);
        Notification::assertNothingSent();
    }

    public function testApproveMutationDecidesTheApplication(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();

        $this->graphQL('
            mutation($id: ID!) {
                approveCorporateApplication(id: $id) {
                    status
                    company_id
                    invite_hash
                }
            }
        ', ['id' => $lead->getId()])
            ->assertSuccessful()
            ->assertJson(['data' => ['approveCorporateApplication' => ['status' => 'approved']]]);

        $this->assertEquals(
            CorporateApplicationStatusEnum::APPROVED->value,
            $lead->fresh()->get(Field::STATUS->value)
        );
    }

    public function testRejectRequiresANonEmptyReason(): void
    {
        $lead = $this->makePendingApplication();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('A rejection reason is required.');

        new CorporateApplicationMutation()->reject(null, [
            'id' => $lead->getId(),
            'reason' => '   ',
        ]);
    }

    public function testAlreadyRejectedApplicationCannotBeApproved(): void
    {
        $lead = $this->makePendingApplication();
        Notification::fake();

        new RejectCorporateApplicationAction($lead, $this->kanvasApp, 'RNC falso')->execute();

        $this->graphQL('
            mutation($id: ID!) {
                approveCorporateApplication(id: $id) { status }
            }
        ', ['id' => $lead->fresh()->getId()])
            ->assertGraphQLErrorMessage('This application was already rejected.');
    }

    public function testNonApplicationLeadIsRejectedByTheMutation(): void
    {
        $lead = $this->makePendingApplication();
        $lead->del(Field::STATUS->value);

        $this->graphQL('
            mutation($id: ID!) {
                approveCorporateApplication(id: $id) { status }
            }
        ', ['id' => $lead->getId()])
            ->assertGraphQLErrorMessage('This lead is not a corporate application.');
    }

    public function testLeadsQueryFiltersTheReviewQueue(): void
    {
        $pending = $this->makePendingApplication();
        Notification::fake();

        $decided = $this->makePendingApplication();
        new RejectCorporateApplicationAction($decided, $this->kanvasApp, 'RNC falso')->execute();

        $response = $this->graphQL('
            query {
                leads(
                    first: 50
                    hasCustomFields: {
                        AND: [
                            { column: NAME, value: "corporate_application_status" }
                            { column: VALUE, operator: IN, value: ["pending", "needs_review"] }
                        ]
                    }
                ) {
                    data { id }
                }
            }
        ')->assertSuccessful();

        $ids = array_column($response->json('data.leads.data'), 'id');

        $this->assertContains((string) $pending->getId(), $ids);
        $this->assertNotContains((string) $decided->getId(), $ids);
    }

    private function makePendingApplication(array $overrides = []): Lead
    {
        $email = $overrides['email'] ?? fake()->unique()->safeEmail();
        $company = Auth::user()->getCurrentCompany();

        $lead = Lead::factory()
            ->withAppAndCompany($this->kanvasApp->getId(), $company->getId())
            ->withReceiverId($this->receiver->getId())
            ->create([
                'email' => $email,
                'firstname' => fake()->firstName(),
                'lastname' => fake()->lastName(),
            ]);

        $lead->set('legal_name', $overrides['legal_name'] ?? 'Empresa de Pruebas SRL');
        $lead->set('commercial_name', 'Empresa Pruebas');
        $lead->set('rnc', $overrides['rnc'] ?? '131123456');
        $lead->set('contact_name', 'Juan Pérez');
        $lead->set('contact_role', 'Gerente');
        $lead->set('contact_email', $email);
        $lead->set('contact_phone', '8095551234');
        $lead->set(Field::STATUS->value, CorporateApplicationStatusEnum::PENDING->value);

        return $lead->fresh();
    }

    private function createReceiver(): LeadReceiver
    {
        $user = Auth::user();
        $company = $user->getCurrentCompany();
        $branch = $company->branch()->firstOrFail();

        return LeadReceiver::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $company->getId(),
            'companies_branches_id' => $branch->getId(),
            'users_id' => $user->getId(),
            'agents_id' => 0,
            'rotations_id' => 0,
            'leads_sources_id' => 0,
            'lead_types_id' => 0,
            'name' => 'Test corporate approval receiver',
            'source_name' => 'test-corporate-approval',
            'is_default' => 0,
            'total_leads' => 0,
        ]);
    }
}
