<?php

declare(strict_types=1);

namespace Tests\Guild\Leads\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Leads\Actions\MergeLeadAction;
use Kanvas\Guild\Leads\Models\Lead;
use Tests\TestCase;

class MergeLeadCampaignRecipientsTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social', 'action_engine'];

    private function makeLead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create();
    }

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

    private function recipient(Campaign $campaign, Lead $lead, int $attempt = 1): CampaignRecipient
    {
        $recipient = CampaignRecipient::pending($campaign, $lead->getId(), null);
        $recipient->attempt = $attempt;
        $recipient->saveOrFail();

        return $recipient;
    }

    public function testRecipientIdFollowsTheLeadToTheTarget(): void
    {
        $source = $this->makeLead();
        $target = $this->makeLead();
        $recipient = $this->recipient($this->campaign(), $source);

        new MergeLeadAction($source, $target)->execute();

        $recipient = $recipient->fresh();
        $this->assertSame($target->getId(), $recipient->leads_id);
        $this->assertSame($target->getId(), $recipient->recipient_id);
        $this->assertSame('lead', $recipient->recipient_type->value);
    }

    public function testACampaignHoldingBothLeadsKeepsOnlyTheTargetsRow(): void
    {
        $source = $this->makeLead();
        $target = $this->makeLead();
        $campaign = $this->campaign();
        $this->recipient($campaign, $source);
        $kept = $this->recipient($campaign, $target);

        new MergeLeadAction($source, $target)->execute();

        $rows = CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId())->get();
        $this->assertCount(1, $rows);
        $this->assertSame($kept->getKey(), $rows->first()->getKey());
    }

    public function testOnlyTheCollidingAttemptIsDroppedAndTheOthersMoveToTheTarget(): void
    {
        $source = $this->makeLead();
        $target = $this->makeLead();
        $campaign = $this->campaign();
        $sourceFirst = $this->recipient($campaign, $source);
        $sourceRetry = $this->recipient($campaign, $source, attempt: 2);
        $targetFirst = $this->recipient($campaign, $target);

        new MergeLeadAction($source, $target)->execute();

        $rows = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->orderBy('attempt')
            ->get();
        $this->assertCount(2, $rows);
        $this->assertSame($targetFirst->getKey(), $rows[0]->getKey());
        $this->assertSame($sourceRetry->getKey(), $rows[1]->getKey());
        $this->assertSame($target->getId(), $rows[1]->leads_id);
        $this->assertSame($target->getId(), $rows[1]->recipient_id);
        $this->assertNull(CampaignRecipient::query()->find($sourceFirst->getKey()));
    }
}
