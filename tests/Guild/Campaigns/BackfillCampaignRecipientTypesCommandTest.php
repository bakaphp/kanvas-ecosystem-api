<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Tests\TestCase;

class BackfillCampaignRecipientTypesCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = [null, 'crm'];

    private function campaign(): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = Companies::factory()->create()->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->message = 'Body';
        $campaign->status = CampaignStatusEnum::SENT->value;
        $campaign->saveOrFail();

        return $campaign;
    }

    private function legacyRecipient(Campaign $campaign, ?int $leadId, ?int $peopleId): CampaignRecipient
    {
        $recipient = CampaignRecipient::pending($campaign, $leadId, $peopleId);
        $recipient->recipient_type = null;
        $recipient->recipient_id = null;
        $recipient->saveOrFail();

        return $recipient;
    }

    public function testFillsTheTypeAndIdFromLeadsAndPeoples(): void
    {
        $campaign = $this->campaign();
        $lead = $this->legacyRecipient($campaign, 41, 42);
        $people = $this->legacyRecipient($campaign, null, 43);

        $this->artisan('kanvas:backfill-campaign-recipient-types', ['--chunk' => 1])->assertSuccessful();

        $this->assertSame('lead', $lead->fresh()->recipient_type->value);
        $this->assertSame(41, $lead->fresh()->recipient_id);
        $this->assertSame('people', $people->fresh()->recipient_type->value);
        $this->assertSame(43, $people->fresh()->recipient_id);
    }

    public function testMarksPeopleOnlyCampaignsAsPeopleAndLeavesMixedOnesAsLead(): void
    {
        $peopleOnly = $this->campaign();
        $this->legacyRecipient($peopleOnly, null, 51);
        $mixed = $this->campaign();
        $this->legacyRecipient($mixed, null, 52);
        $this->legacyRecipient($mixed, 53, null);

        $this->artisan('kanvas:backfill-campaign-recipient-types')->assertSuccessful();

        $this->assertSame('people', $peopleOnly->fresh()->recipient_type->value);
        $this->assertSame('lead', $mixed->fresh()->recipient_type->value);
    }

    public function testRowsSharingACampaignAndLeadGetSeparateAttemptsAndARerunChangesNothing(): void
    {
        $campaign = $this->campaign();
        $first = $this->legacyRecipient($campaign, 71, null);
        $second = $this->legacyRecipient($campaign, 71, null);

        $this->artisan('kanvas:backfill-campaign-recipient-types')->assertSuccessful();

        $this->assertSame(1, $first->fresh()->attempt);
        $this->assertSame(2, $second->fresh()->attempt);
        $this->assertSame(71, $second->fresh()->recipient_id);

        $this->artisan('kanvas:backfill-campaign-recipient-types')->assertSuccessful();

        $this->assertSame(1, $first->fresh()->attempt);
        $this->assertSame(2, $second->fresh()->attempt);
    }

    public function testALegacyRowCollidingWithAnAlreadyTypedRowTakesTheNextAttempt(): void
    {
        $campaign = $this->campaign();
        $typed = CampaignRecipient::pending($campaign, 81, null);
        $typed->saveOrFail();
        $legacy = $this->legacyRecipient($campaign, 81, null);

        $this->artisan('kanvas:backfill-campaign-recipient-types')->assertSuccessful();

        $this->assertSame(1, $typed->fresh()->attempt);
        $this->assertSame(2, $legacy->fresh()->attempt);
    }

    public function testALeadRowThatAlsoNamesAPersonKeepsTheAttemptTheLeadPassGaveIt(): void
    {
        $campaign = $this->campaign();
        $typed = CampaignRecipient::pending($campaign, 91, null);
        $typed->saveOrFail();
        $legacyLead = $this->legacyRecipient($campaign, 91, 92);
        $firstPerson = $this->legacyRecipient($campaign, null, 92);
        $secondPerson = $this->legacyRecipient($campaign, null, 92);

        $this->artisan('kanvas:backfill-campaign-recipient-types')->assertSuccessful();

        $this->assertSame(1, $typed->fresh()->attempt);
        $this->assertSame(2, $legacyLead->fresh()->attempt);
        $this->assertSame('lead', $legacyLead->fresh()->recipient_type->value);
        $this->assertSame(1, $firstPerson->fresh()->attempt);
        $this->assertSame(2, $secondPerson->fresh()->attempt);
    }

    public function testDryRunReportsCollisionsAndFlippingCampaignsWithoutWriting(): void
    {
        $campaign = $this->campaign();
        $this->legacyRecipient($campaign, 91, null);
        $duplicate = $this->legacyRecipient($campaign, 91, null);
        $peopleOnly = $this->campaign();
        $this->legacyRecipient($peopleOnly, null, 92);

        $this->artisan('kanvas:backfill-campaign-recipient-types', ['--dry-run' => true])
            ->expectsOutputToContain('would get a new attempt')
            ->expectsOutputToContain('People-only campaigns that would flip')
            ->assertSuccessful();

        $this->assertSame(1, $duplicate->fresh()->attempt);
        $this->assertSame('lead', $peopleOnly->fresh()->recipient_type->value);
    }

    public function testDryRunWritesNothing(): void
    {
        $recipient = $this->legacyRecipient($this->campaign(), 61, null);

        $this->artisan('kanvas:backfill-campaign-recipient-types', ['--dry-run' => true])->assertSuccessful();

        $this->assertNull(
            DB::connection('crm')
                ->table('lead_campaign_recipients')
                ->where('id', $recipient->getKey())
                ->value('recipient_type')
        );
    }
}
