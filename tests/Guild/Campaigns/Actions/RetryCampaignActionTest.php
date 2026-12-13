<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Messages\DataTransferObject\Tracking;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\RetryCampaignAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessLeadCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

final class RetryCampaignActionTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private function campaign(CampaignStatusEnum $status): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->currentApp()->getId();
        $campaign->companies_id = $this->currentCompany()->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'sms';
        $campaign->message = 'Batch body';
        $campaign->status = $status->value;
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        return $campaign;
    }

    private function recipient(Campaign $campaign, CampaignRecipientStatusEnum $status, ?int $peopleId = null): CampaignRecipient
    {
        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: $peopleId);
        $recipient->status = $status->value;
        $recipient->saveOrFail();

        return $recipient;
    }

    /**
     * A failed recipient whose send reached the ledger, with the delivery left in the given state.
     */
    private function failedWithDelivery(Campaign $campaign, DeliveryStatusEnum $deliveryStatus, string $number): CampaignRecipient
    {
        $person = $this->personWithCellphone($number);
        $recipient = $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED, $person->getId());

        $this->communication()
            ->send($person, 'Batch body', channels: ['sms'], tracking: new Tracking(campaignRecipientId: $recipient->getId()))
            ->delivery(ChannelTypeEnum::SMS)
            ->forceFill(['status' => $deliveryStatus])
            ->saveOrFail();

        return $recipient;
    }

    public function testResendsOnlyWhatCertainlyNeverLeft(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $campaign = $this->campaign(CampaignStatusEnum::FAILED);

        $sent = $this->recipient($campaign, CampaignRecipientStatusEnum::SENT);
        $neverReachedTheLedger = $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);
        $deliveryFailed = $this->failedWithDelivery($campaign, DeliveryStatusEnum::FAILED, '+18095550201');
        $outcomeLost = $this->failedWithDelivery($campaign, DeliveryStatusEnum::UNKNOWN, '+18095550202');
        Queue::fake();

        $result = new RetryCampaignAction($campaign)->execute();

        $this->assertSame(2, $result['retried']);
        $this->assertSame([$outcomeLost->getId()], $result['left_alone']->modelKeys());
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $neverReachedTheLedger->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $deliveryFailed->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $outcomeLost->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $sent->refresh()->status);

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->failed_count);
        Queue::assertPushed(ProcessLeadCampaignJob::class);
    }

    public function testACampaignStillSendingIsNotRetried(): void
    {
        Queue::fake();
        $campaign = $this->campaign(CampaignStatusEnum::SENDING);
        $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);

        $this->expectException(ValidationException::class);

        new RetryCampaignAction($campaign)->execute();
    }

    public function testTheRetriedRunKeepsWhatTheFirstRunSent(): void
    {
        Queue::fake();
        $campaign = $this->campaign(CampaignStatusEnum::FAILED);
        $this->recipient($campaign, CampaignRecipientStatusEnum::SENT);
        $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);

        new RetryCampaignAction($campaign)->execute();
        new ProcessLeadCampaignJob($this->currentApp(), $campaign)->handle();

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertSame(0, $campaign->failed_count);
    }
}
