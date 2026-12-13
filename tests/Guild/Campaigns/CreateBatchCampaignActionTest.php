<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Actions\CreateBatchCampaignAction;
use Kanvas\Guild\Campaigns\Actions\RetryCampaignAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessLeadCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Models\People;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CreateBatchCampaignActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'social'];

    private function person(Companies $company): People
    {
        return People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
    }

    public function testPerRecipientAttachmentsAndVariablesAreStoredOnTheRecipient(): void
    {
        Queue::fake();
        $company = Companies::factory()->create();
        $withExtras = $this->person($company);
        $plain = $this->person($company);

        $campaign = new CreateBatchCampaignAction(
            app: app(Apps::class),
            company: $company,
            user: auth()->user(),
            channel: 'email',
            message: 'Hello',
            subject: 'Subject',
            eligibleRecipients: [
                [
                    'people_id' => $withExtras->getId(),
                    'attachment_urls' => ['https://example.test/PA1.pdf'],
                    'variables' => ['Saludo' => 'Hola'],
                ],
                ['people_id' => $plain->getId()],
            ],
        )->execute();

        $extras = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('peoples_id', $withExtras->getId())
            ->firstOrFail();
        $this->assertSame(['https://example.test/PA1.pdf'], $extras->attachment_urls);
        $this->assertSame(['Saludo' => 'Hola'], $extras->variables);

        $bare = CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('peoples_id', $plain->getId())
            ->firstOrFail();
        $this->assertNull($bare->attachment_urls);
        $this->assertNull($bare->variables);
    }

    public function testACampaignWhoseJobNeverReachedTheQueueIsFiledFailedForARetry(): void
    {
        $company = Companies::factory()->create();
        $person = $this->person($company);
        $real = app(Dispatcher::class);
        $dispatcher = Mockery::mock($real);
        $dispatcher->shouldReceive('dispatch')
            ->with(Mockery::type(ProcessLeadCampaignJob::class))
            ->andThrow(new RuntimeException('queue down'));
        $dispatcher->shouldReceive('dispatch')->withAnyArgs()->andReturnUsing(fn (mixed $job): mixed => $real->dispatch($job));
        $this->app->instance(Dispatcher::class, $dispatcher);

        try {
            new CreateBatchCampaignAction(
                app: app(Apps::class),
                company: $company,
                user: auth()->user(),
                channel: 'email',
                message: 'Hello',
                subject: 'Subject',
                eligibleRecipients: [['people_id' => $person->getId()]],
            )->execute();
            $this->fail('The dispatch failure should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('queue down', $e->getMessage());
        }

        $campaign = Campaign::query()->where('companies_id', $company->getId())->latest('id')->firstOrFail();
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->status);
        $this->assertSame(1, $campaign->failed_count);
        $recipient = $campaign->recipients()->firstOrFail();
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $recipient->status);
        $this->assertSame('not_queued', $recipient->reason);

        $this->app->instance(Dispatcher::class, $real);
        Queue::fake();
        $this->assertSame(1, new RetryCampaignAction($campaign)->execute()['retried']);
    }

    public function testACancelThatCommittedWhileThePushFailedStaysCancelled(): void
    {
        $company = Companies::factory()->create();
        $person = $this->person($company);
        $real = app(Dispatcher::class);
        $dispatcher = Mockery::mock($real);
        $dispatcher->shouldReceive('dispatch')
            ->with(Mockery::type(ProcessLeadCampaignJob::class))
            ->andReturnUsing(function (ProcessLeadCampaignJob $job): never {
                Campaign::query()->whereKey($job->campaign->getId())->update(['status' => CampaignStatusEnum::CANCELLED->value]);

                throw new RuntimeException('queue down');
            });
        $dispatcher->shouldReceive('dispatch')->withAnyArgs()->andReturnUsing(fn (mixed $job): mixed => $real->dispatch($job));
        $this->app->instance(Dispatcher::class, $dispatcher);

        try {
            new CreateBatchCampaignAction(
                app: app(Apps::class),
                company: $company,
                user: auth()->user(),
                channel: 'email',
                message: 'Hello',
                subject: 'Subject',
                eligibleRecipients: [['people_id' => $person->getId()]],
                scheduledAt: now()->addDay(),
            )->execute();
            $this->fail('The dispatch failure should reach the caller.');
        } catch (RuntimeException) {
        }

        $campaign = Campaign::query()->where('companies_id', $company->getId())->latest('id')->firstOrFail();
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->status);
    }

    public function testAScheduledCampaignsRetryDeadlineCountsFromItsSendTime(): void
    {
        Queue::fake();
        $company = Companies::factory()->create();
        $sendAt = now()->addDays(3);

        new CreateBatchCampaignAction(
            app: app(Apps::class),
            company: $company,
            user: auth()->user(),
            channel: 'email',
            message: 'Hello',
            subject: 'Subject',
            eligibleRecipients: [['people_id' => $this->person($company)->getId()]],
            scheduledAt: $sendAt,
        )->execute();

        Queue::assertPushed(
            ProcessLeadCampaignJob::class,
            fn (ProcessLeadCampaignJob $job): bool => $job->retryUntil() > $sendAt->copy()->addHour(),
        );
    }
}
