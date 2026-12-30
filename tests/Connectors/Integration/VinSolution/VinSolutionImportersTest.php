<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Baka\Enums\StateEnums;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\ImportLeadAction;
use Kanvas\Connectors\VinSolution\DataTransferObject\Lead as LeadData;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Handlers\VinSolutionHandler;
use Kanvas\Connectors\VinSolution\Importers\VinSolutionLeadsImporter;
use Kanvas\Connectors\VinSolution\Importers\VinSolutionUsersImporter;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Templates\UserCredentials;
use Kanvas\Regions\Models\Regions;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Imports\Enums\IntegrationImportStatusEnum;
use Kanvas\Workflow\Integrations\Imports\Importers\IntegrationImporter;
use Kanvas\Workflow\Integrations\Imports\Jobs\RunIntegrationImportJob;
use Kanvas\Workflow\Integrations\Imports\Models\IntegrationImport;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Models\Integrations;
use Override;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\TestCase;

final class VinSolutionImportersTest extends TestCase
{
    use DatabaseTransactions;
    use HasThrowawayCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'social', 'workflow'];

    private Apps $kanvasApp;
    private Users $kanvasUser;
    private Companies $company;
    private IntegrationsCompany $integrationCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        /** @var Users $user */
        $user = auth()->user();
        $this->kanvasUser = $user;
        $this->company = $this->freshCompany();
        $this->company->set(ConfigurationEnum::COMPANY->value, 4242);

        $this->integrationCompany = IntegrationsCompany::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'integrations_id' => $this->vinSolutionIntegration()->getId(),
            'region_id' => $this->region()->getId(),
            'status_id' => Status::where('slug', 'active')->where('apps_id', 0)->firstOrFail()->getId(),
            'is_active' => true,
        ]);
    }

    public function testTheHandlerOffersUsersThenLeads(): void
    {
        $importables = $this->integrationCompany->importables();

        $this->assertSame(['users', 'leads'], array_column($importables, 'entity'));
        $this->assertInstanceOf(
            VinSolutionUsersImporter::class,
            $this->integrationCompany->importerFor('users', $this->kanvasUser)
        );
        $this->assertInstanceOf(
            VinSolutionLeadsImporter::class,
            $this->integrationCompany->importerFor('leads', $this->kanvasUser)
        );
    }

    public function testImportsAreRefusedWithoutADealerId(): void
    {
        $this->company->del(ConfigurationEnum::COMPANY->value);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('no VinSolutions dealer id');

        $this->integrationCompany->importerFor('users', $this->kanvasUser)->prepare([]);
    }

    public function testAMissingUserIsCreatedLinkedAndEmailedTheirOwnPassword(): void
    {
        Notification::fake();
        $email = 'vin-staff+' . uniqid() . '@example.com';

        $run = $this->runUsers([$this->vinUser(501, $email)], ['create_missing' => true]);

        $user = Users::getByEmail($email);

        $this->assertSame(IntegrationImportStatusEnum::COMPLETED, $run->status);
        $this->assertSame(1, $run->created);
        $this->assertTrue($user->isMemberOf($this->company));
        $this->assertSame(501, (int) $user->get(ConfigurationEnum::getUserKey($this->company, $user)));
        Notification::assertSentTo(
            $user,
            UserCredentials::class,
            fn (UserCredentials $notification) => strlen((string) $notification->data['password']) === 12
        );
    }

    public function testSkipCredentialsEmailCreatesTheUserWithoutEmailingThem(): void
    {
        Notification::fake();
        $email = 'vin-staff+' . uniqid() . '@example.com';

        $run = $this->runUsers(
            [$this->vinUser(505, $email)],
            ['create_missing' => true, 'skip_credentials_email' => true]
        );

        $user = Users::getByEmail($email);

        $this->assertSame(1, $run->created);
        $this->assertTrue($user->isMemberOf($this->company));
        Notification::assertNothingSent();
    }

    public function testTheCredentialsEmailPrintsTheUsernameAndPassword(): void
    {
        UserCredentials::ensureTemplate();

        $html = new UserCredentials($this->kanvasUser, ['app' => $this->kanvasApp, 'company' => $this->company])
            ->setData(['password' => 'S3cret-pass!', 'user' => $this->kanvasUser, 'company' => $this->company])
            ->getEmailContent();

        $this->assertStringContainsString($this->kanvasUser->email, $html);
        $this->assertStringContainsString('S3cret-pass!', $html);
    }

    public function testAnExistingUserFromAnotherCompanyIsAddedToTheDealerAndNotEmailed(): void
    {
        Notification::fake();

        $run = $this->runUsers([$this->vinUser(502, $this->kanvasUser->email)], ['create_missing' => true]);

        $this->assertSame(1, $run->updated);
        $this->assertTrue($this->kanvasUser->isMemberOf($this->company));
        $userKey = ConfigurationEnum::getUserKey($this->company, $this->kanvasUser);
        $this->assertSame(502, (int) $this->kanvasUser->get($userKey));
        Notification::assertNothingSent();
    }

    public function testACompanyMemberWithoutTheAppLinkGetsIt(): void
    {
        $this->company->associateUser(
            $this->kanvasUser,
            StateEnums::ON->getValue(),
            $this->company->defaultBranch()->firstOrFail()
        );

        $this->runUsers([$this->vinUser(506, $this->kanvasUser->email)], []);

        $this->assertSame(
            $this->company->getId(),
            UsersRepository::belongsToThisApp($this->kanvasUser, $this->kanvasApp, $this->company)->companies_id
        );
    }

    public function testWithoutCreateMissingAnUnknownUserIsSkipped(): void
    {
        $email = 'vin-staff+' . uniqid() . '@example.com';

        $run = $this->runUsers([$this->vinUser(503, $email), $this->vinUser(504, '')], []);

        $this->assertSame(2, $run->skipped);
        $this->assertSame(0, $run->created);
        $this->assertNull(Users::where('email', $email)->first());
    }

    public function testLeadsAreRefusedUntilTheActingUserIsLinked(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Import users first');

        $this->integrationCompany->importerFor('leads', $this->kanvasUser)->prepare([]);
    }

    public function testANewLeadIsImportedAndNobodyIsContactedByDefault(): void
    {
        $this->linkKanvasUser();
        $vinLeadId = $this->newVinLeadId();

        $run = $this->runLeads([$this->vinLeadRow($vinLeadId, 'Internet')], []);

        $lead = $this->leadFor($vinLeadId);

        $this->assertSame(IntegrationImportStatusEnum::COMPLETED, $run->status);
        $this->assertSame(1, $run->created);
        $this->assertNull($lead->get('downloaded_from_vin_solution'));
        $this->assertNull($lead->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    public function testImportingALeadAgainUpdatesIt(): void
    {
        $this->linkKanvasUser();
        $vinLeadId = $this->newVinLeadId();
        $this->runLeads([$this->vinLeadRow($vinLeadId, 'Internet')], []);

        $run = $this->runLeads([$this->vinLeadRow($vinLeadId, 'Internet')], []);

        $this->assertSame(0, $run->created);
        $this->assertSame(1, $run->updated);
    }

    public function testReimportClearsStaleBdAgentFieldsWithoutClearingTheManager(): void
    {
        $this->linkKanvasUser();
        $vinLeadId = $this->newVinLeadId();
        $lead = Lead::factory()->withAppAndCompany($this->kanvasApp->getId(), $this->company->getId())->create();
        $lead->set(CustomFieldEnum::LEAD_MANAGER->value, 'Mark Manager');
        $name = CustomFieldEnum::LEAD_BD_AGENT->value;
        $userId = CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value;
        $import = function (array $team) use ($lead, $vinLeadId): void {
            $fields = LeadData::dealerTeamFields(
                $team,
                $this->company,
                $this->kanvasUser,
                $vinLeadId
            )['custom_fields'];
            $this->assertSame(CustomFieldEnum::LEADS->value, array_key_first($fields));
            $lead->setCustomFields($fields);
            $lead->saveCustomFields();
        };

        $import([['RoleName' => 'BD Agent', 'UserId' => 777, 'FullName' => 'Bea Agent']]);
        $this->assertSame('Bea Agent', $lead->getCustomField($name)?->value);
        $this->assertSame($this->kanvasUser->getId(), (int) $lead->getCustomField($userId)?->value);

        $import([['RoleName' => 'BD Agent', 'UserId' => 778, 'FullName' => 'New Agent']]);
        $this->assertSame('New Agent', $lead->getCustomField($name)?->value);
        $this->assertNull($lead->getCustomField($userId)?->value);

        $import([]);
        $this->assertNull($lead->getCustomField($name)?->value);
        $this->assertNull($lead->getCustomField($userId)?->value);
        $this->assertSame('Mark Manager', $lead->getCustomField(CustomFieldEnum::LEAD_MANAGER->value)?->value);
    }

    public function testAServiceLeadKanvasNeverImportedIsSkipped(): void
    {
        $this->linkKanvasUser();
        $vinLeadId = $this->newVinLeadId();

        $run = $this->runLeads([$this->vinLeadRow($vinLeadId, 'Service')], []);

        $this->assertSame(1, $run->skipped);
        $this->assertNull(
            Lead::getByCustomFieldTransactionSafe(CustomFieldEnum::LEADS->value, $vinLeadId, $this->company)
        );
    }

    public function testStartConversationSetsTheChannelOnTheImportedLead(): void
    {
        $this->linkKanvasUser();
        $vinLeadId = $this->newVinLeadId();

        $this->runLeads([$this->vinLeadRow($vinLeadId, 'Internet')], ['start_conversation' => true]);

        $lead = $this->leadFor($vinLeadId);

        $this->assertTrue((bool) $lead->get('downloaded_from_vin_solution'));
        $this->assertNotNull($lead->get('lead_first_contacted_cli_at'));
    }

    public function testANewLeadOfAnyTypeIsMarkedAsDownloadedWhenAskedAndNobodyIsContacted(): void
    {
        $vinLeadId = $this->newVinLeadId();

        $this->leadActionWithoutVinSolutions()->execute(
            $this->vinLeadRow($vinLeadId, 'Phone'),
            startConversation: false,
            markDownloaded: true
        );

        $lead = $this->leadFor($vinLeadId);

        $this->assertTrue((bool) $lead->get('downloaded_from_vin_solution'));
        $this->assertSame('2026-12-18T10:00:00Z', $lead->get('vin_solution_date_in'));
        $this->assertNull($lead->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertNull($lead->get('lead_first_contacted_cli_at'));
    }

    public function testALeadKanvasAlreadyHadIsNotMarkedAsDownloaded(): void
    {
        $vinLeadId = $this->newVinLeadId();
        $action = $this->leadActionWithoutVinSolutions();
        $action->execute($this->vinLeadRow($vinLeadId, 'Internet'), startConversation: false);

        $action->execute($this->vinLeadRow($vinLeadId, 'Internet'), startConversation: false, markDownloaded: true);

        $this->assertNull($this->leadFor($vinLeadId)->get('downloaded_from_vin_solution'));
    }

    public function testStartConversationDoesNotStartItAgainWhenThePullAlreadyDid(): void
    {
        $this->linkKanvasUser();
        $vinLeadId = $this->newVinLeadId();

        $this->runLeads([$this->vinLeadRow($vinLeadId, 'Internet')], ['start_conversation' => true], 'email');

        $lead = $this->leadFor($vinLeadId);

        $this->assertSame('email', $lead->get(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertNull($lead->get('lead_first_contacted_cli_at'));
    }

    /**
     * @param list<User> $vinUsers
     */
    private function runUsers(array $vinUsers, array $options): IntegrationImport
    {
        return $this->runImport(
            'users',
            $options,
            new class ($this->integrationCompany, $this->kanvasUser, $vinUsers) extends VinSolutionUsersImporter {
                public function __construct(
                    IntegrationsCompany $integrationCompany,
                    Users $user,
                    private readonly array $users
                ) {
                    parent::__construct($integrationCompany, $user);
                }

                #[Override]
                protected function vinUsers(): array
                {
                    return $this->users;
                }
            }
        );
    }

    private function runLeads(
        array $rows,
        array $options,
        ?string $channelSetByPull = null
    ): IntegrationImport {
        $action = $this->leadActionWithoutVinSolutions($channelSetByPull);

        return $this->runImport(
            'leads',
            $options,
            new class ($this->integrationCompany, $this->kanvasUser, $rows, $action) extends VinSolutionLeadsImporter {
                public function __construct(
                    IntegrationsCompany $integrationCompany,
                    Users $user,
                    private readonly array $rows,
                    private readonly ImportLeadAction $action
                ) {
                    parent::__construct($integrationCompany, $user);
                }

                #[Override]
                protected function activeLeadRows(Users $actingUser): array
                {
                    return $this->rows;
                }

                #[Override]
                protected function leadAction(Users $actingUser): ImportLeadAction
                {
                    return $this->action;
                }
            }
        );
    }

    /**
     * Pulling a lead from VinSolutions is replaced by creating it the way PullLeadAction leaves it:
     * a Kanvas lead carrying the VinSolutions lead id.
     */
    private function leadActionWithoutVinSolutions(?string $channelSetByPull = null): ImportLeadAction
    {
        $action = new class ($this->kanvasApp, $this->company, $this->kanvasUser) extends ImportLeadAction {
            public ?string $channelSetByPull = null;

            #[Override]
            protected function pull(int $vinLeadId, bool $skipUnimportedServiceLeads): array
            {
                $lead = Lead::getByCustomFieldTransactionSafe(
                    CustomFieldEnum::LEADS->value,
                    $vinLeadId,
                    $this->company
                ) ?? Lead::factory()
                        ->withAppAndCompany($this->app->getId(), $this->company->getId())
                        ->create();
                $lead->set(CustomFieldEnum::LEADS->value, $vinLeadId);

                if ($this->channelSetByPull !== null) {
                    $lead->set(LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value, $this->channelSetByPull);
                }

                return [['id' => $lead->getId()]];
            }
        };
        $action->channelSetByPull = $channelSetByPull;

        return $action;
    }

    private function runImport(string $entity, array $options, IntegrationImporter $importer): IntegrationImport
    {
        $run = IntegrationImport::create([
            'apps_id' => $this->integrationCompany->apps_id,
            'companies_id' => $this->company->getId(),
            'integrations_id' => $this->integrationCompany->integrations_id,
            'integrations_companies_id' => $this->integrationCompany->getId(),
            'users_id' => $this->kanvasUser->getId(),
            'entity' => $entity,
            'status' => IntegrationImportStatusEnum::QUEUED,
            'options' => $importer->prepare($options),
            'queued_at' => Carbon::now(),
        ]);

        new class ($run, $importer) extends RunIntegrationImportJob {
            public function __construct(IntegrationImport $run, private readonly IntegrationImporter $seamImporter)
            {
                parent::__construct($run);
            }

            #[Override]
            protected function importer(): IntegrationImporter
            {
                return $this->seamImporter;
            }
        }->handle();

        return $run->refresh();
    }

    private function linkKanvasUser(): void
    {
        $this->kanvasUser->set(ConfigurationEnum::getUserKey($this->company, $this->kanvasUser), 777);
    }

    private function vinUser(int $id, string $email): User
    {
        return new User([
            'UserId' => $id,
            'UserGroup' => null,
            'UserTypes' => [],
            'EmailAddress' => $email,
            'FullName' => 'Pat Seller',
            'FirstName' => 'Pat',
            'LastName' => 'Seller',
            'IlmAccess' => 'Salesperson',
        ]);
    }

    private function vinLeadRow(int $vinLeadId, string $leadType): array
    {
        return ['leadId' => $vinLeadId, 'leadType' => $leadType, 'createdUtc' => '2026-12-18T10:00:00Z'];
    }

    private function newVinLeadId(): int
    {
        return random_int(900_000_000, 1_999_999_999);
    }

    private function leadFor(int $vinLeadId): Lead
    {
        $lead = Lead::getByCustomFieldTransactionSafe(CustomFieldEnum::LEADS->value, $vinLeadId, $this->company);
        $this->assertInstanceOf(Lead::class, $lead);

        return $lead;
    }

    private function region(): Regions
    {
        return Regions::getDefault($this->company, $this->kanvasApp) ?? Regions::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => 0,
            'name' => 'Region ' . uniqid(),
            'is_default' => 1,
            'is_deleted' => 0,
        ]);
    }

    private function vinSolutionIntegration(): Integrations
    {
        return Integrations::where('name', IntegrationsEnum::VIN_SOLUTION->value)->first() ?? Integrations::create([
            'apps_id' => 0,
            'name' => IntegrationsEnum::VIN_SOLUTION->value,
            'handler' => VinSolutionHandler::class,
            'type' => 'key',
        ]);
    }
}
