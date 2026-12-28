<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\AddRecipientsToCampaignAction;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\Enums\AudienceSkipReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Events\CampaignAudienceBuilt;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Services\UserCampaignAudienceService;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Enums\EmailSuppressionReasonEnum;
use Kanvas\Notifications\Enums\NotificationTypesEnum;
use Kanvas\Notifications\Models\EmailSuppression;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\MakesCampaignUsers;

#[Group('serial')]
final class UserCampaignAudienceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignUsers;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    private Apps $tenant;
    private Companies $sender;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.signing_secret' => 'audience-secret']);

        $this->tenant = app(Apps::class);
        $this->sender = Companies::factory()->create();
        $this->tenant->set(UserCampaignSettingEnum::ALLOWED_COMPANY_ID->value, $this->sender->getId());
        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
    }

    protected function tearDown(): void
    {
        foreach (UserCampaignSettingEnum::cases() as $setting) {
            $this->tenant->del($setting->value);
        }

        parent::tearDown();
    }

    public function testOnlyUsersOfThisAppAreWalked(): void
    {
        $otherApp = Apps::query()->where('id', '!=', $this->tenant->getId())->first();

        if ($otherApp === null) {
            $this->markTestSkipped('The test database has a single app.');
        }

        $mine = $this->member();
        $foreign = $this->member(profile: ['apps_id' => $otherApp->getId()]);

        $verdicts = $this->verdicts();

        $this->assertArrayHasKey($mine->getId(), $verdicts);
        $this->assertArrayNotHasKey($foreign->getId(), $verdicts);
    }

    public function testAnEligibleUserHasNoSkipReason(): void
    {
        $user = $this->member();

        $this->assertNull($this->verdicts()[$user->getId()]);
    }

    public function testAUserWithoutAnEmailIsSkipped(): void
    {
        $user = $this->member(['email' => '']);

        $this->assertSame(AudienceSkipReasonEnum::NO_EMAIL, $this->verdicts()[$user->getId()]);
    }

    public function testAnInactiveProfileIsSkipped(): void
    {
        $user = $this->member(profile: ['is_active' => 0]);

        $this->assertSame(AudienceSkipReasonEnum::INACTIVE, $this->verdicts()[$user->getId()]);
    }

    public function testABannedUserIsSkipped(): void
    {
        $user = $this->member(profile: ['banned' => 1]);

        $this->assertSame(AudienceSkipReasonEnum::BANNED, $this->verdicts()[$user->getId()]);
    }

    public function testAUserWhoMutedMarketingIsSkipped(): void
    {
        $user = $this->member();
        $this->muteMarketing($user);

        $this->assertSame(AudienceSkipReasonEnum::MARKETING_DISABLED, $this->verdicts()[$user->getId()]);
    }

    public function testASuppressedAddressIsSkipped(): void
    {
        $user = $this->member();
        EmailSuppression::query()->create([
            'apps_id' => $this->tenant->getId(),
            'email' => EmailSuppression::normalizeEmail($user->email),
            'reason' => EmailSuppressionReasonEnum::HARD_BOUNCE,
            'source' => 'mailgun',
            'suppressed_at' => now(),
        ]);

        $this->assertSame(AudienceSkipReasonEnum::BOUNCED, $this->verdicts()[$user->getId()]);
    }

    public function testADoNotContactPersonInTheSendingCompanyBlocksTheAddress(): void
    {
        $user = $this->member();
        $this->personWithEmail($this->sender, $user->email)->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        $this->assertSame(AudienceSkipReasonEnum::DO_NOT_CONTACT, $this->verdicts()[$user->getId()]);
    }

    public function testADoNotContactPersonInAnotherCompanyDoesNotBlockTheAddress(): void
    {
        $user = $this->member();
        $otherCompany = Companies::factory()->create();
        $this->personWithEmail($otherCompany, $user->email)
            ->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, true);

        $this->assertNull($this->verdicts()[$user->getId()]);
    }

    public function testRolesNamedInTheSettingAreLeftOutByProfileRoleAndByAssignment(): void
    {
        $roleName = 'audience-excluded-' . uniqid();
        $roleId = $this->role($roleName);
        $this->tenant->set(UserCampaignSettingEnum::EXCLUDED_ROLES->value, [$roleName]);

        $byProfileRole = $this->member(profile: ['user_role' => $roleId]);
        $byAssignment = $this->member();
        $this->assignRole($roleId, $byAssignment);
        $untouched = $this->member();

        $verdicts = $this->verdicts();

        $this->assertSame(AudienceSkipReasonEnum::EXCLUDED_ROLE, $verdicts[$byProfileRole->getId()]);
        $this->assertSame(AudienceSkipReasonEnum::EXCLUDED_ROLE, $verdicts[$byAssignment->getId()]);
        $this->assertNull($verdicts[$untouched->getId()]);
    }

    public function testTheSecondUserWithTheSameAddressIsADuplicate(): void
    {
        $address = 'twin-' . uniqid() . '@example.test';
        $first = $this->member(['email' => $address]);
        $second = $this->member(['email' => strtoupper($address)]);

        $verdicts = $this->verdicts();

        $this->assertNull($verdicts[$first->getId()]);
        $this->assertSame(AudienceSkipReasonEnum::DUPLICATE, $verdicts[$second->getId()]);
    }

    public function testAUserMailedInsideTheFrequencyWindowIsSkipped(): void
    {
        $this->tenant->set(UserCampaignSettingEnum::MIN_DAYS_BETWEEN_CAMPAIGNS->value, 7);
        $recent = $this->member();
        $old = $this->member();
        $earlier = $this->campaign();
        $this->recipientRow($earlier, $recent, now()->subDays(2));
        $this->recipientRow($earlier, $old, now()->subDays(20));

        $verdicts = $this->verdicts();

        $this->assertSame(AudienceSkipReasonEnum::FREQUENCY_CAP, $verdicts[$recent->getId()]);
        $this->assertNull($verdicts[$old->getId()]);
    }

    public function testAFrequencyCapLongerThanTheRetentionIsRefused(): void
    {
        $this->tenant->set(UserCampaignSettingEnum::MIN_DAYS_BETWEEN_CAMPAIGNS->value, 45);

        $this->expectException(ValidationException::class);

        $this->verdicts();
    }

    public function testTheProfileFiltersNarrowTheAudience(): void
    {
        $verified = $this->member(profile: ['is_verified' => 1]);
        $unverified = $this->member(profile: ['is_verified' => 0]);

        $verdicts = $this->verdicts(['verified_email' => true]);

        $this->assertArrayHasKey($verified->getId(), $verdicts);
        $this->assertArrayNotHasKey($unverified->getId(), $verdicts);
    }

    public function testTheRoleFilterKeepsOnlyUsersWithTheNamedRole(): void
    {
        $roleName = 'audience-included-' . uniqid();
        $holder = $this->member(profile: ['user_role' => $this->role($roleName)]);
        $other = $this->member();

        $verdicts = $this->verdicts(['roles' => [$roleName]]);

        $this->assertArrayHasKey($holder->getId(), $verdicts);
        $this->assertArrayNotHasKey($other->getId(), $verdicts);
    }

    public function testTheRoleFilterAlsoMatchesABouncerAssignment(): void
    {
        $roleName = 'audience-assigned-' . uniqid();
        $holder = $this->member();
        $this->assignRole($this->role($roleName), $holder);
        $other = $this->member();

        $verdicts = $this->verdicts(['roles' => [$roleName]]);

        $this->assertArrayHasKey($holder->getId(), $verdicts);
        $this->assertArrayNotHasKey($other->getId(), $verdicts);
    }

    public function testAnUnknownRoleInTheFiltersIsRefusedByName(): void
    {
        try {
            $this->verdicts(['roles' => ['no-such-role-xyz']]);
            $this->fail('An unknown role was accepted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('no-such-role-xyz', $exception->getMessage());
        }
    }

    public function testADuplicateAddressIsCaughtAcrossChunks(): void
    {
        $address = 'across-' . uniqid() . '@example.test';
        $first = $this->member(['email' => $address]);
        $second = $this->member(['email' => $address]);

        $verdicts = $this->verdicts(chunkSize: 1);

        $this->assertNull($verdicts[$first->getId()]);
        $this->assertSame(AudienceSkipReasonEnum::DUPLICATE, $verdicts[$second->getId()]);
    }

    public function testAnAddressLongerThanTheDestinationColumnIsSkipped(): void
    {
        $user = $this->member(['email' => str_repeat('a', 185) . '@example.test']);

        $this->assertSame(AudienceSkipReasonEnum::NO_EMAIL, $this->verdicts()[$user->getId()]);
    }

    public function testADryRunDoesNotCreateTheMarketingType(): void
    {
        NotificationTypes::query()
            ->where('apps_id', $this->tenant->getId())
            ->where('name', NotificationTypesEnum::MARKETING->value)
            ->delete();
        $this->member();

        $this->service()->preview();

        $this->assertNull(new EnsureMarketingNotificationTypeAction($this->tenant)->find());
    }

    public function testAnOptedOutContactBlocksItsAddress(): void
    {
        $user = $this->member();
        $person = $this->personWithEmail($this->sender, $user->email);
        $person->contacts()->update(['is_opt_out' => 1]);

        $this->assertSame(AudienceSkipReasonEnum::DO_NOT_CONTACT, $this->verdicts()[$user->getId()]);
    }

    public function testThePreviewExclusionCountEqualsTheSkippedRowsWritten(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $this->member(profile: ['banned' => 1]);
        $this->member(['email' => '']);
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);

        $preview = $this->service()->preview();
        $this->runBuild($campaign);

        $skipped = $this->rowsOf($campaign, CampaignRecipientStatusEnum::SKIPPED);

        $this->assertSame($preview->excludedCount(), $skipped->count());
    }

    public function testACampaignCancelledBeforeTheBuildCompletesStaysCancelledAndFiresNoEvent(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);
        $job = new BuildCampaignAudienceJob($campaign, []);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::CANCELLED->value]);

        new ReflectionMethod($job, 'completeBuild')->invoke($job, $campaign);

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        Event::assertNotDispatched(CampaignAudienceBuilt::class);
    }

    public function testTheJobDoesNothingWhenTheCampaignIsNotBuilding(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $this->member();
        $campaign = $this->campaign(CampaignStatusEnum::CANCELLED);

        $this->runBuild($campaign);

        $this->assertSame(0, $this->rowCount($campaign));
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        Event::assertNotDispatched(CampaignAudienceBuilt::class);
    }

    public function testThePreviewGroupsExclusionsAndMasksTheSamples(): void
    {
        $this->member(['email' => 'sample-' . uniqid() . '@example.test']);
        $this->member(profile: ['banned' => 1]);

        $preview = $this->service()->preview()->toArray();

        $this->assertGreaterThanOrEqual(1, $preview['eligible']);
        $this->assertLessThanOrEqual(5, count($preview['samples']));
        $this->assertGreaterThanOrEqual(1, $preview['exclusions'][AudienceSkipReasonEnum::BANNED->value]);

        foreach ($preview['samples'] as $sample) {
            $this->assertStringContainsString('***@', $sample['email']);
        }
    }

    public function testThePreviewCountEqualsTheSendableRowsTheJobWrites(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $this->member();
        $this->member();
        $this->member(profile: ['banned' => 1]);
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);

        $preview = $this->service()->preview();
        $this->runBuild($campaign);

        $pending = $this->rowsOf($campaign, CampaignRecipientStatusEnum::PENDING);
        $campaign->refresh();

        $this->assertSame($preview->eligible, $pending->count());
        $this->assertSame($preview->eligible, $campaign->total_recipients);
        $this->assertSame($preview->excludedCount(), $campaign->skipped_count);
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->status);
        $this->assertTrue($pending->every(fn (CampaignRecipient $row): bool => $row->destination !== null));
        $this->assertTrue($pending->every(fn (CampaignRecipient $row): bool => $row->attempt === 1));
        Event::assertDispatched(CampaignAudienceBuilt::class);
    }

    public function testSkippedUsersGetARowWithTheirReason(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $banned = $this->member(profile: ['banned' => 1]);
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);

        $this->runBuild($campaign);

        $row = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('recipient_id', $banned->getId())
            ->firstOrFail();

        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $row->status);
        $this->assertSame(AudienceSkipReasonEnum::BANNED->value, $row->reason);
        $this->assertSame(RecipientTypeEnum::USER, $row->recipient_type);
    }

    public function testRerunningAnInterruptedBuildAddsNoDuplicates(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $this->member();
        $this->member();
        $this->member();
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);

        $this->runBuild($campaign);
        $complete = $this->rowCount($campaign);

        CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->orderBy('id')
            ->limit(2)
            ->delete();
        $campaign->status = CampaignStatusEnum::BUILDING->value;
        $campaign->saveOrFail();

        $this->runBuild($campaign);

        $this->assertSame($complete, $this->rowCount($campaign));
        $this->assertSame(
            $complete,
            CampaignRecipient::query()
                ->where('lead_campaigns_id', $campaign->getId())
                ->distinct()
                ->count('recipient_id')
        );
    }

    public function testACampaignOverTheSizeCapIsCancelledWithTheCountAndWritesNothing(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $this->member();
        $this->member();
        $this->tenant->set(UserCampaignSettingEnum::SIZE_CAP->value, 1);
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);

        $this->runBuild($campaign);
        $campaign->refresh();

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
        $this->assertStringContainsString('eligible users', $campaign->settings['audience_error']);
        $this->assertSame(0, $this->rowCount($campaign));
        Event::assertNotDispatched(CampaignAudienceBuilt::class);
    }

    public function testAnAudienceThatGrowsPastTheCapWhileItIsBuiltIsCancelled(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $this->member();
        $this->member();
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);
        DB::connection('crm')->listen(function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'insert ignore into `lead_campaign_recipients`')) {
                $this->tenant->set(UserCampaignSettingEnum::SIZE_CAP->value, 1);
            }
        });

        $this->runBuild($campaign);

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertStringContainsString('eligible users', $campaign->settings['audience_error']);
        Event::assertNotDispatched(CampaignAudienceBuilt::class);
    }

    public function testARetriedBuildDropsWhatTheInterruptedOneWrote(): void
    {
        Event::fake([CampaignAudienceBuilt::class]);
        $moved = $this->member();
        $left = $this->member();
        $campaign = $this->campaign(CampaignStatusEnum::BUILDING);
        $this->runBuild($campaign);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::BUILDING->value]);

        $address = 'moved-' . uniqid() . '@example.com';
        Users::query()->whereKey($moved->getId())->update(['email' => $address]);
        UsersAssociatedApps::query()
            ->where('users_id', $left->getId())
            ->where('apps_id', $this->tenant->getId())
            ->update(['is_deleted' => 1]);

        $this->runBuild($campaign);

        $rows = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->get()
            ->keyBy('recipient_id');
        $this->assertSame($address, $rows[$moved->getId()]->destination);
        $this->assertFalse($rows->has($left->getId()));
    }

    public function testAnotherCompanyIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        new UserCampaignGate($this->tenant)->assertMayMailAppUsers(Companies::factory()->create());
    }

    public function testAnAppWithoutTheSettingIsRefused(): void
    {
        $this->tenant->del(UserCampaignSettingEnum::ALLOWED_COMPANY_ID->value);

        $this->expectException(ValidationException::class);

        new UserCampaignGate($this->tenant)->assertMayMailAppUsers($this->sender);
    }

    public function testTheAllowedCompanyPassesAndNeedsTheSigningSecret(): void
    {
        $gate = new UserCampaignGate($this->tenant);

        $gate->assertMayMailAppUsers($this->sender);

        config(['campaigns.signing_secret' => null]);

        $this->expectException(ValidationException::class);

        $gate->assertMayMailAppUsers($this->sender);
    }

    public function testRecipientsCannotBeAddedToAnApprovedScheduledUserCampaign(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SCHEDULED, RecipientTypeEnum::USER);
        $campaign->scheduled_at = now()->addDay();
        $campaign->approval_request_id = 123;
        $campaign->saveOrFail();
        $person = People::factory()
            ->withAppId($this->tenant->getId())
            ->withCompanyId($this->sender->getId())
            ->withUserId(auth()->user()->getId())
            ->create();

        $this->assertFalse(AddRecipientsToCampaignAction::canAddTo($campaign));

        try {
            new AddRecipientsToCampaignAction($campaign)->execute([['people_id' => $person->getId()]]);
            $this->fail('A user campaign accepted a People recipient.');
        } catch (ValidationException) {
            $this->assertSame(0, $this->rowCount($campaign));
        }
    }

    public function testRecipientsCannotBeAddedToAnyCampaignWithAnApprovalRequest(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::SCHEDULED, RecipientTypeEnum::LEAD);
        $campaign->scheduled_at = now()->addDay();
        $campaign->approval_request_id = 456;
        $campaign->saveOrFail();

        $this->assertFalse(AddRecipientsToCampaignAction::canAddTo($campaign));
    }

    private function service(array $criteria = [], int $chunkSize = 1000): UserCampaignAudienceService
    {
        return new UserCampaignAudienceService(
            app: $this->tenant,
            company: $this->sender,
            criteria: AudienceCriteria::from($criteria),
            chunkSize: $chunkSize,
        );
    }

    private function verdicts(array $criteria = [], int $chunkSize = 1000): array
    {
        $verdicts = [];

        foreach ($this->service($criteria, $chunkSize)->chunks() as $members) {
            foreach ($members as $member) {
                $verdicts[$member->userId] = $member->skipReason;
            }
        }

        return $verdicts;
    }

    private function role(string $name): int
    {
        return (int) DB::connection('ecosystem')->table('roles')->insertGetId([
            'name' => $name,
            'title' => $name,
            'scope' => RolesEnums::getScope($this->tenant),
        ]);
    }

    private function assignRole(int $roleId, Users $user): void
    {
        DB::connection('ecosystem')->table('assigned_roles')->insert([
            'role_id' => $roleId,
            'entity_id' => $user->getId(),
            'entity_type' => Users::class,
            'scope' => RolesEnums::getScope($this->tenant),
        ]);
    }

    private function runBuild(Campaign $campaign, array $criteria = []): void
    {
        new BuildCampaignAudienceJob($campaign, $criteria)->handle();
    }

    private function personWithEmail(Companies $company, string $email): People
    {
        $person = People::factory()
            ->withAppId($this->tenant->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->addEmail($email);

        return $person;
    }

    private function campaign(
        CampaignStatusEnum $status = CampaignStatusEnum::SENT,
        RecipientTypeEnum $type = RecipientTypeEnum::USER,
    ): Campaign {
        $campaign = new Campaign();
        $campaign->apps_id = $this->tenant->getId();
        $campaign->companies_id = $this->sender->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->message = '';
        $campaign->recipient_type = $type;
        $campaign->status = $status->value;
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        return $campaign;
    }

    private function recipientRow(Campaign $campaign, Users $user, mixed $sentAt): void
    {
        $row = new CampaignRecipient();
        $row->apps_id = $campaign->apps_id;
        $row->companies_id = $campaign->companies_id;
        $row->lead_campaigns_id = $campaign->getId();
        $row->recipient_type = RecipientTypeEnum::USER;
        $row->recipient_id = $user->getId();
        $row->status = CampaignRecipientStatusEnum::SENT->value;
        $row->attempt = 1;
        $row->sent_at = $sentAt;
        $row->saveOrFail();
    }

    private function rowsOf(Campaign $campaign, CampaignRecipientStatusEnum $status): mixed
    {
        return CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('status', $status->value)
            ->get();
    }

    private function rowCount(Campaign $campaign): int
    {
        return CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->count();
    }
}
