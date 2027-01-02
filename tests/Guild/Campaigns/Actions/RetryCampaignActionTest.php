<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns\Actions;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Communication\Messages\DataTransferObject\Tracking;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Guild\Campaigns\Actions\RetryCampaignAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

#[Group('serial')]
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

    private function recipient(
        Campaign $campaign,
        CampaignRecipientStatusEnum $status,
        ?int $peopleId = null
    ): CampaignRecipient {
        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: $peopleId);
        $recipient->status = $status->value;
        $recipient->saveOrFail();

        return $recipient;
    }

    /**
     * A recipient whose send reached the ledger, with the delivery left in the given state.
     */
    private function recipientWithDelivery(
        Campaign $campaign,
        DeliveryStatusEnum $deliveryStatus,
        string $number,
        CampaignRecipientStatusEnum $status = CampaignRecipientStatusEnum::FAILED
    ): CampaignRecipient {
        $person = $this->personWithCellphone($number);
        $recipient = $this->recipient($campaign, $status, $person->getId());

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
        $deliveryFailed = $this->recipientWithDelivery($campaign, DeliveryStatusEnum::FAILED, '+18095550201');
        $outcomeLost = $this->recipientWithDelivery($campaign, DeliveryStatusEnum::UNKNOWN, '+18095550202');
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
        Queue::assertPushed(ProcessCampaignJob::class);
    }

    public function testARowAWorkerLeftUnconfirmedIsResentOnlyWhenTheLedgerNeverSawIt(): void
    {
        $this->useFakeProvider();
        $this->defaultSmsConnection();
        $campaign = $this->campaign(CampaignStatusEnum::SENT);

        $diedBeforeTheLedger = $this->recipient($campaign, CampaignRecipientStatusEnum::UNCONFIRMED);
        $diedAfterTheLedger = $this->recipientWithDelivery(
            $campaign,
            DeliveryStatusEnum::UNKNOWN,
            '+18095550203',
            CampaignRecipientStatusEnum::UNCONFIRMED
        );
        Queue::fake();

        $result = new RetryCampaignAction($campaign)->execute();

        $this->assertSame(1, $result['retried']);
        $this->assertSame([$diedAfterTheLedger->getId()], $result['left_alone']->modelKeys());
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $diedBeforeTheLedger->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::UNCONFIRMED->value, $diedAfterTheLedger->refresh()->status);
        Queue::assertPushed(ProcessCampaignJob::class);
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
        new ProcessCampaignJob($this->currentApp(), $campaign)->handle();

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertSame(0, $campaign->failed_count);
    }

    public function testACampaignWhoseJobNeverReachedTheQueueIsPutBackAsItWas(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::FAILED);
        $recipient = $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);
        $recipient->reason = 'email_not_composed';
        $recipient->saveOrFail();
        $unconfirmed = $this->recipient($campaign, CampaignRecipientStatusEnum::UNCONFIRMED);
        $campaign->syncCounts();
        $campaign->saveOrFail();
        // Only the campaign job fails to queue; anything an observer dispatches on the way still runs.
        $real = app(Dispatcher::class);
        $dispatcher = Mockery::mock($real);
        $dispatcher->shouldReceive('dispatch')
            ->with(Mockery::type(ProcessCampaignJob::class))
            ->andThrow(new RuntimeException('queue down'));
        $dispatcher->shouldReceive('dispatch')->withAnyArgs()->andReturnUsing(fn (mixed $job): mixed => $real->dispatch($job));
        $this->app->instance(Dispatcher::class, $dispatcher);

        try {
            new RetryCampaignAction($campaign)->execute();
            $this->fail('The dispatch failure should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('queue down', $e->getMessage());
        }

        $recipient->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $recipient->status);
        $this->assertSame('email_not_composed', $recipient->reason);
        $this->assertSame(CampaignRecipientStatusEnum::UNCONFIRMED->value, $unconfirmed->refresh()->status);
        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->status);
        $this->assertSame(1, $campaign->failed_count);
    }

    public function testAScheduledLaunchThatNeverQueuedKeepsItsSendTime(): void
    {
        Queue::fake();
        $campaign = $this->campaign(CampaignStatusEnum::FAILED);
        $campaign->scheduled_at = now()->addDay();
        $campaign->saveOrFail();
        $recipient = $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);
        $recipient->reason = 'not_queued';
        $recipient->saveOrFail();

        new RetryCampaignAction($campaign)->execute();

        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $campaign->refresh()->status);
        Queue::assertPushed(
            ProcessCampaignJob::class,
            fn (ProcessCampaignJob $job): bool => $job->delay !== null
                && $campaign->scheduled_at->equalTo($job->delay)
        );
    }

    public function testACancelThatLandsBeforeAFailedDispatchStands(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::FAILED);
        $campaign->scheduled_at = now()->addDay();
        $campaign->saveOrFail();
        $recipient = $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);
        $recipient->reason = 'not_queued';
        $recipient->saveOrFail();
        $real = app(Dispatcher::class);
        $dispatcher = Mockery::mock($real);
        $dispatcher->shouldReceive('dispatch')
            ->with(Mockery::type(ProcessCampaignJob::class))
            ->andReturnUsing(function () use ($campaign): never {
                new CancelCampaignAction($campaign)->execute();

                throw new RuntimeException('queue down');
            });
        $dispatcher->shouldReceive('dispatch')->withAnyArgs()->andReturnUsing(fn (mixed $job): mixed => $real->dispatch($job));
        $this->app->instance(Dispatcher::class, $dispatcher);

        try {
            new RetryCampaignAction($campaign)->execute();
            $this->fail('The dispatch failure should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('queue down', $e->getMessage());
        }

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $recipient->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $recipient->status);
        $this->assertSame('cancelled', $recipient->reason);
    }

    public function testSomeoneAddedBeforeAFailedDispatchIsFiledForTheNextRetry(): void
    {
        $campaign = $this->campaign(CampaignStatusEnum::FAILED);
        $campaign->scheduled_at = now()->addDay();
        $campaign->saveOrFail();
        $recipient = $this->recipient($campaign, CampaignRecipientStatusEnum::FAILED);
        $recipient->reason = 'not_queued';
        $recipient->saveOrFail();
        $added = null;
        $real = app(Dispatcher::class);
        $dispatcher = Mockery::mock($real);
        $dispatcher->shouldReceive('dispatch')
            ->with(Mockery::type(ProcessCampaignJob::class))
            ->andReturnUsing(function () use ($campaign, &$added): never {
                $added = $this->recipient($campaign, CampaignRecipientStatusEnum::PENDING);

                throw new RuntimeException('queue down');
            });
        $dispatcher->shouldReceive('dispatch')->withAnyArgs()->andReturnUsing(fn (mixed $job): mixed => $real->dispatch($job));
        $this->app->instance(Dispatcher::class, $dispatcher);

        try {
            new RetryCampaignAction($campaign)->execute();
            $this->fail('The dispatch failure should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('queue down', $e->getMessage());
        }

        $added->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $added->status);
        $this->assertSame('not_queued', $added->reason);
        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->status);
        $this->assertSame(2, $campaign->failed_count);
    }
}
