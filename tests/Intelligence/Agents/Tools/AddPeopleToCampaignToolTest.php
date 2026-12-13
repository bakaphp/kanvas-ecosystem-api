<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\AddPeopleToCampaignTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

class AddPeopleToCampaignToolTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'social'];

    private function scheduledCampaign(Companies $company): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = $company->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::SCHEDULED->value;
        $campaign->scheduled_at = now()->addHour();
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        return $campaign;
    }

    private function freshPerson(Companies $company): People
    {
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->contacts()->delete();

        return $person;
    }

    private function tool(Companies $company, ?Users $user = null): AddPeopleToCampaignTool
    {
        return new AddPeopleToCampaignTool()->withContext(app(Apps::class), $company, $user ?? auth()->user());
    }

    public function testAddsEligiblePeopleToAScheduledCampaign(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($company);

        $eligible = $this->freshPerson($company);
        $eligible->addEmail('eligible@example.com');

        $noContact = $this->freshPerson($company);

        $result = $this->tool($company)->__invoke(
            campaign_id: $campaign->getId(),
            people_ids: [$eligible->getId(), $noContact->getId()],
        );

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $result['added']);
        $this->assertCount(1, $result['excluded']);
        $this->assertSame(1, $campaign->refresh()->total_recipients);
        $this->assertSame($eligible->getId(), $campaign->recipients()->first()->peoples_id);
    }

    public function testRejectsAddingToACampaignThatIsAlreadySent(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($company);
        $campaign->status = CampaignStatusEnum::SENT->value;
        $campaign->saveOrFail();

        $eligible = $this->freshPerson($company);
        $eligible->addEmail('eligible@example.com');

        $result = $this->tool($company)->__invoke(campaign_id: $campaign->getId(), people_ids: [$eligible->getId()]);

        $this->assertSame('error', $result['status']);
        $this->assertSame(0, $campaign->recipients()->count());
    }

    public function testPeopleFromAnotherCompanyAreNotFoundNotLeaked(): void
    {
        $company = Companies::factory()->create();
        $otherCompany = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($company);

        $foreignPerson = $this->freshPerson($otherCompany);
        $foreignPerson->addEmail('foreign@example.com');

        $result = $this->tool($company)->__invoke(campaign_id: $campaign->getId(), people_ids: [$foreignPerson->getId()]);

        $this->assertSame('error', $result['status']);
        $this->assertSame(0, $campaign->recipients()->count());
    }

    public function testCampaignFromAnotherCompanyIsNotFound(): void
    {
        $company = Companies::factory()->create();
        $otherCompany = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($otherCompany);

        $person = $this->freshPerson($company);
        $person->addEmail('person@example.com');

        $result = $this->tool($company)->__invoke(campaign_id: $campaign->getId(), people_ids: [$person->getId()]);

        $this->assertSame('error', $result['status']);
        $this->assertSame('not_found', $result['outcome']);
    }

    public function testNonAdminIsRejected(): void
    {
        // A bare factory user has no roles → isAdmin() is false.
        $nonAdmin = Users::factory()->create();
        $company = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($company);

        $result = $this->tool($company, $nonAdmin)->__invoke(campaign_id: $campaign->getId(), people_ids: [1]);

        $this->assertSame('error', $result['status']);
        $this->assertSame('denied', $result['outcome']);
        $this->assertStringContainsString('administrator', $result['message']);
    }

    public function testAPersonWithTheirOwnFileCanJoinACampaignThatPairedFiles(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($company);
        $campaign->criteria = ['attachment_match_field' => 'participant_id'];
        $campaign->saveOrFail();
        $withFile = $this->freshPerson($company);
        $withFile->addEmail('with-file-' . uniqid() . '@example.com');
        $withoutFile = $this->freshPerson($company);
        $withoutFile->addEmail('without-file-' . uniqid() . '@example.com');

        $result = $this->tool($company)->__invoke(
            campaign_id: $campaign->getId(),
            people_ids: [$withoutFile->getId()],
            recipients: [['person_id' => $withFile->getId(), 'attachment_urls' => 'https://x.test/PA1.pdf']],
        );

        $this->assertSame('ok', $result['outcome']);
        $this->assertSame(1, $result['added']);
        $this->assertSame(['missing_attachment'], array_column($result['excluded'], 'compliance_status'));
        $row = $campaign->recipients()->firstOrFail();
        $this->assertSame($withFile->getId(), (int) $row->peoples_id);
        $this->assertSame(['https://x.test/PA1.pdf'], $row->attachment_urls);
    }

    public function testARowsDeclaredPersonWinsOverAStrayPeopleId(): void
    {
        $company = Companies::factory()->create();
        $campaign = $this->scheduledCampaign($company);
        $declared = $this->freshPerson($company);
        $declared->addEmail('declared-' . uniqid() . '@example.com');
        $stray = $this->freshPerson($company);
        $stray->addEmail('stray-' . uniqid() . '@example.com');

        $result = $this->tool($company)->__invoke(
            campaign_id: $campaign->getId(),
            recipients: [[
                'person_id' => $declared->getId(),
                'people_id' => $stray->getId(),
                'attachment_urls' => 'https://x.test/declared.pdf',
            ]],
        );

        $this->assertSame(1, $result['added']);
        $row = $campaign->recipients()->firstOrFail();
        $this->assertSame($declared->getId(), (int) $row->peoples_id);
        $this->assertSame(['https://x.test/declared.pdf'], $row->attachment_urls);
    }
}
