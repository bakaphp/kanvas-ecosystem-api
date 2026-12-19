<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\PruneCampaignRecipientsAction;
use Kanvas\Guild\Campaigns\Actions\ResendCampaignToUserAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\MakesCampaignUsers;
use Tests\Traits\MakesTemplates;
use Tests\Traits\MakesUserCampaignTools;

#[Group('serial')]
final class ResendCampaignToUserActionTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignUsers;
    use MakesTemplates;
    use MakesUserCampaignTools;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareUserCampaignTenant();
    }

    protected function tearDown(): void
    {
        $this->releaseUserCampaignTenant();

        parent::tearDown();
    }

    public function testAnAttemptThatWasNeverMadeAndWentBackToPendingIsReclaimedByTheResend(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENT);
        $orphan = $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::PENDING);

        $resent = new ResendCampaignToUserAction($campaign, $member, auth()->user())->execute();

        $this->assertSame($orphan->getId(), $resent->getId());
        $this->assertSame(1, (int) $resent->attempt);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $resent->status);
        $this->assertSame(1, CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->count());
        Notification::assertSentToTimes($member, CampaignNotification::class, 1);
    }

    public function testAnAttemptWhoseLeaseExpiredWithoutBeingMadeIsReclaimed(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::FAILED);
        $stale = $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENDING);
        CampaignRecipient::query()->whereKey($stale->getId())->update([
            'claim_token' => 'dead-worker',
            'claimed_at' => now()->subSeconds(CampaignClaims::LEASE_SECONDS + 60),
        ]);

        $resent = new ResendCampaignToUserAction($campaign, $member, auth()->user())->execute();

        $this->assertSame($stale->getId(), $resent->getId());
        $this->assertNotSame('dead-worker', $resent->claim_token);
        Notification::assertSentToTimes($member, CampaignNotification::class, 1);
    }

    public function testAnAttemptThatIsGenuinelyActiveIsStillRefused(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENDING);
        $live = $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENDING);
        CampaignRecipient::query()->whereKey($live->getId())->update([
            'claim_token' => 'live-worker',
            'claimed_at' => now(),
        ]);
        $pendingMember = $this->audienceMember();
        $this->campaignRow($campaign, $pendingMember, CampaignRecipientStatusEnum::PENDING);

        $this->assertResendRefused($campaign, $member);
        $this->assertResendRefused($campaign, $pendingMember);
        $this->assertSame('live-worker', $live->refresh()->claim_token);
        Notification::assertNothingSent();
    }

    public function testAResendIsRefusedOnceTheCampaignRecipientHistoryWasPruned(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::SENT);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::SENT);
        new PruneCampaignRecipientsAction($campaign)->pruneDeliveredRows(now()->addDay());

        $message = null;

        try {
            new ResendCampaignToUserAction($campaign->refresh(), $member, auth()->user())->execute();
        } catch (ValidationException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertStringContainsString('pruned', (string) $message);
        Notification::assertNothingSent();
    }

    public function testABuildThatExhaustsItsRetriesLeavesTheCampaignFailedNotBuilding(): void
    {
        $building = $this->userCampaign(CampaignStatusEnum::BUILDING);
        $scheduled = $this->userCampaign(CampaignStatusEnum::SCHEDULED);

        new BuildCampaignAudienceJob($building, [])->failed(new RuntimeException('boom'));
        new BuildCampaignAudienceJob($scheduled, [])->failed(new RuntimeException('boom'));

        $this->assertSame(CampaignStatusEnum::FAILED->value, $building->refresh()->status);
        $this->assertSame('build_failed', $building->settings['audience_error']);
        $this->assertArrayHasKey('finished_at', $building->settings);
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, Campaign::query()->find($scheduled->getId())->status);
    }

    public function testACampaignWhoseBuildFailedBeforeApprovalCannotBeResent(): void
    {
        $member = $this->audienceMember();
        $campaign = $this->userCampaign(CampaignStatusEnum::BUILDING);
        $this->campaignRow($campaign, $member, CampaignRecipientStatusEnum::PENDING);

        new BuildCampaignAudienceJob($campaign, [])->failed(new RuntimeException('boom'));

        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->refresh()->status);
        $this->assertResendRefused($campaign, $member);
        Notification::assertNothingSent();
    }

    private function assertResendRefused(Campaign $campaign, Users $user): void
    {
        $refused = false;

        try {
            new ResendCampaignToUserAction($campaign, $user, auth()->user())->execute();
        } catch (ValidationException) {
            $refused = true;
        }

        $this->assertTrue($refused);
    }
}
