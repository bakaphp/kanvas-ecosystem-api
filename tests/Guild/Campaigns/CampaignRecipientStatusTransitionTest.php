<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Actions\RecordCampaignRecipientOpenAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CampaignRecipientStatusTransitionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = [null, 'crm'];

    private function recipientIn(CampaignRecipientStatusEnum $status): CampaignRecipient
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = Companies::factory()->create()->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->message = '';
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->status = CampaignStatusEnum::SENDING->value;
        $campaign->saveOrFail();

        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $recipient->recipient_type = RecipientTypeEnum::USER;
        $recipient->recipient_id = auth()->user()->getId();
        $recipient->status = $status->value;
        $recipient->saveOrFail();

        return $recipient;
    }

    public static function allowedTransitions(): array
    {
        return [
            'pending to sending' => ['pending', 'sending'],
            'sending to sent' => ['sending', 'sent'],
            'sending to unconfirmed' => ['sending', 'unconfirmed'],
            'sent to delivered' => ['sent', 'delivered'],
            'sent to failed' => ['sent', 'failed'],
            'unconfirmed to sent' => ['unconfirmed', 'sent'],
            'unconfirmed to delivered' => ['unconfirmed', 'delivered'],
            'unconfirmed to failed' => ['unconfirmed', 'failed'],
        ];
    }

    public static function refusedTransitions(): array
    {
        return [
            'delivered to failed' => ['delivered', 'failed'],
            'failed to delivered' => ['failed', 'delivered'],
            'delivered to sent' => ['delivered', 'sent'],
            'failed to sent' => ['failed', 'sent'],
            'sent to sending' => ['sent', 'sending'],
            'sent to unconfirmed' => ['sent', 'unconfirmed'],
            'skipped to sending' => ['skipped', 'sending'],
            'delivered to delivered' => ['delivered', 'delivered'],
        ];
    }

    #[DataProvider('allowedTransitions')]
    public function testAdvancesForward(string $from, string $to): void
    {
        $recipient = $this->recipientIn(CampaignRecipientStatusEnum::from($from));

        $this->assertTrue($recipient->advanceTo(CampaignRecipientStatusEnum::from($to)));
        $this->assertSame($to, $recipient->fresh()->status);
    }

    #[DataProvider('refusedTransitions')]
    public function testNeverMovesBackwardOrBetweenFinalStates(string $from, string $to): void
    {
        $recipient = $this->recipientIn(CampaignRecipientStatusEnum::from($from));

        $this->assertFalse($recipient->advanceTo(CampaignRecipientStatusEnum::from($to)));
        $this->assertSame($from, $recipient->fresh()->status);
    }

    public function testDeliveredStampsTheDeliveryTime(): void
    {
        $recipient = $this->recipientIn(CampaignRecipientStatusEnum::SENT);

        $recipient->advanceTo(CampaignRecipientStatusEnum::DELIVERED);

        $this->assertNotNull($recipient->fresh()->delivered_at);
    }

    public function testAStaleInstanceCannotOverwriteAFinalStatus(): void
    {
        $recipient = $this->recipientIn(CampaignRecipientStatusEnum::SENT);
        $stale = CampaignRecipient::query()->findOrFail($recipient->getKey());

        $recipient->advanceTo(CampaignRecipientStatusEnum::FAILED);

        $this->assertFalse($stale->advanceTo(CampaignRecipientStatusEnum::DELIVERED));
        $this->assertSame('failed', $recipient->fresh()->status);
    }

    public function testAnOpenStampsTheTimeButNeverDropsADeliveredStatus(): void
    {
        $delivered = $this->recipientIn(CampaignRecipientStatusEnum::DELIVERED);
        $sent = $this->recipientIn(CampaignRecipientStatusEnum::SENT);

        new RecordCampaignRecipientOpenAction($delivered)->execute();
        new RecordCampaignRecipientOpenAction($sent)->execute();

        $this->assertSame('delivered', $delivered->fresh()->status);
        $this->assertNotNull($delivered->fresh()->opened_at);
        $this->assertSame(1, $delivered->fresh()->open_count);
        $this->assertSame('opened', $sent->fresh()->status);
    }

    public function testSentStampsSentAtOnlyWhenItIsEmpty(): void
    {
        $recipient = $this->recipientIn(CampaignRecipientStatusEnum::SENDING);

        $recipient->advanceTo(CampaignRecipientStatusEnum::SENT);

        $this->assertNotNull($recipient->fresh()->sent_at);
    }

    public function testPendingSetsTheRecipientTypeAndId(): void
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();

        $lead = CampaignRecipient::pending($campaign, leadId: 7, peopleId: 9);
        $people = CampaignRecipient::pending($campaign, leadId: null, peopleId: 9);

        $this->assertSame(RecipientTypeEnum::LEAD, $lead->recipient_type);
        $this->assertSame(7, $lead->recipient_id);
        $this->assertSame(RecipientTypeEnum::PEOPLE, $people->recipient_type);
        $this->assertSame(9, $people->recipient_id);
    }
}
