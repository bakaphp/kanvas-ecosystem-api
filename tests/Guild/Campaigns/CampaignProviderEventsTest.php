<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Campaigns\Actions\ApplyCampaignEventAction;
use Kanvas\Guild\Campaigns\Actions\PruneCampaignEventsAction;
use Kanvas\Guild\Campaigns\Actions\RecordCampaignProviderEventAction;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignProviderEvent;
use Kanvas\Guild\Campaigns\Enums\AudienceSkipReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignEffectEventEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignEventStateEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignEvent;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Services\UserCampaignAudienceService;
use Kanvas\Guild\Campaigns\Support\CampaignRouting;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Actions\LiftEmailSuppressionAction;
use Kanvas\Notifications\Models\EmailSuppression;
use Kanvas\Notifications\Models\UsersNotificationsSettings;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\MakesCampaignProviderEvents;
use Tests\Traits\MakesCampaignUsers;

#[Group('serial')]
final class CampaignProviderEventsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignProviderEvents;
    use MakesCampaignUsers;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    private Apps $tenant;
    private Companies $sender;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.signing_secret' => 'events-secret', 'campaigns.previous_signing_secret' => null]);

        $this->tenant = app(Apps::class);
        $this->sender = Companies::factory()->create();
        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
    }

    public static function eventTable(): array
    {
        return [
            'accepted' => [DeliveryStatusEnum::ACCEPTED, null, CampaignRecipientStatusEnum::SENT],
            'delivered' => [DeliveryStatusEnum::DELIVERED, null, CampaignRecipientStatusEnum::DELIVERED],
            'opened' => [DeliveryStatusEnum::READ, null, CampaignRecipientStatusEnum::DELIVERED],
            'complained' => [
                DeliveryStatusEnum::DELIVERED,
                CampaignEffectEventEnum::COMPLAINED,
                CampaignRecipientStatusEnum::DELIVERED,
            ],
            'unsubscribed' => [
                DeliveryStatusEnum::DELIVERED,
                CampaignEffectEventEnum::UNSUBSCRIBED,
                CampaignRecipientStatusEnum::DELIVERED,
            ],
            'permanent failure' => [
                DeliveryStatusEnum::FAILED,
                CampaignEffectEventEnum::FAILED,
                CampaignRecipientStatusEnum::FAILED,
            ],
        ];
    }

    #[DataProvider('eventTable')]
    public function testEachEventSettlesAnUnconfirmedRow(
        DeliveryStatusEnum $status,
        ?CampaignEffectEventEnum $effect,
        CampaignRecipientStatusEnum $expected,
    ): void {
        $row = $this->sentRow(CampaignRecipientStatusEnum::UNCONFIRMED);

        $this->record($this->event($row, $status, $effect));

        $row->refresh();
        $this->assertSame($expected->value, $row->status);

        if ($expected === CampaignRecipientStatusEnum::DELIVERED) {
            $this->assertNotNull($row->delivered_at);
        }
    }

    public function testATemporaryFailureAfterDeliveredChangesNothing(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $deliveredAt = $row->refresh()->delivered_at;

        $result = $this->record($this->event($row, DeliveryStatusEnum::ACCEPTED));

        $this->assertFalse($result['advanced']);
        $this->assertSame(CampaignRecipientStatusEnum::DELIVERED->value, $row->refresh()->status);
        $this->assertEquals($deliveredAt, $row->delivered_at);
    }

    public function testTheTwoFinalStatesNeverOverwriteEachOther(): void
    {
        $failed = $this->sentRow(CampaignRecipientStatusEnum::FAILED);
        $delivered = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);

        $this->record($this->event($failed, DeliveryStatusEnum::DELIVERED));
        $this->record($this->event($delivered, DeliveryStatusEnum::FAILED, CampaignEffectEventEnum::FAILED));

        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $failed->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::DELIVERED->value, $delivered->refresh()->status);
    }

    public function testARepeatedBounceChangesNothingTheSecondTime(): void
    {
        $row = $this->sentRow();
        $user = $this->userOf($row);
        $event = $this->event(
            row: $row,
            status: DeliveryStatusEnum::FAILED,
            effect: CampaignEffectEventEnum::FAILED,
            eventId: 'evt-repeat',
        );

        $this->record($event);
        $suppressedAt = $this->suppression($user)->suppressed_at;
        $second = $this->record($event);

        $this->assertSame('already applied', $second['effect']);
        $this->assertSame(1, CampaignEvent::query()->where('provider_event_id', 'evt-repeat')->count());
        $record = CampaignEvent::query()->where('provider_event_id', 'evt-repeat')->firstOrFail();
        $this->assertSame(CampaignEventStateEnum::APPLIED, $record->state);
        $this->assertSame(1, $record->attempts);
        $this->assertNotNull($record->applied_at);
        $this->assertEquals($suppressedAt, $this->suppression($user)->suppressed_at);
    }

    public function testAPermanentFailureSuppressesAUserWithNoPeopleRowAndTheNextAudienceExcludesIt(): void
    {
        $user = $this->member();
        $this->assertNull($this->verdict($user));
        $row = $this->sentRow(user: $user);

        $this->record($this->event(
            row: $row,
            status: DeliveryStatusEnum::FAILED,
            effect: CampaignEffectEventEnum::FAILED,
            code: '550',
            message: 'mailbox unavailable',
        ));

        $suppression = $this->suppression($user);
        $this->assertSame('mailgun', $suppression->source);
        $this->assertSame('550', $suppression->provider_code);
        $this->assertSame($user->getId(), (int) $suppression->users_id);
        $this->assertSame($row->getId(), (int) $suppression->campaign_recipient_id);
        $this->assertSame(AudienceSkipReasonEnum::BOUNCED, $this->verdict($user));
    }

    public function testAnUnknownRecipientUuidIsIgnored(): void
    {
        $row = $this->sentRow();
        $event = $this->event($row, DeliveryStatusEnum::DELIVERED);
        $this->pruneRow($row);

        $result = $this->record($event);

        $this->assertSame('No recipient row for this event, ignored', $result['message']);
        $this->assertSame(0, CampaignEvent::query()->where('recipient_uuid', $row->uuid)->count());
    }

    public function testALateEventFromTheOriginalSendSettlesTheOriginalRowNotTheResend(): void
    {
        $original = $this->sentRow(CampaignRecipientStatusEnum::UNCONFIRMED);
        $resend = $this->userRow(
            $this->campaignOf($original),
            $this->userOf($original),
            CampaignRecipientStatusEnum::SENT,
            attempt: 2,
        );

        $this->record($this->event($original, DeliveryStatusEnum::DELIVERED));

        $this->assertSame(CampaignRecipientStatusEnum::DELIVERED->value, $original->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $resend->refresh()->status);
    }

    public function testAComplaintAfterTheRowWasPrunedTurnsMarketingOffAndOptsOutOnlyThatAddress(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $user = $this->userOf($row);
        $person = $this->personWithEmail($this->sender, $user->email);
        $person->addEmail('second-address@example.test');
        $event = $this->event($row, DeliveryStatusEnum::DELIVERED, CampaignEffectEventEnum::COMPLAINED);
        $this->pruneRow($row);

        $this->record($event);

        $this->assertFalse($this->marketingEnabled($user));
        $this->assertTrue($this->isOptedOut($person, $user->email));
        $this->assertFalse($this->isOptedOut($person, 'second-address@example.test'));
        $this->assertFalse((bool) $person->refresh()->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
    }

    public function testAnUnsubscribeOptsOutTheAddressOnlyInTheSendingCompany(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $user = $this->userOf($row);
        $here = $this->personWithEmail($this->sender, $user->email);
        $elsewhere = $this->personWithEmail(Companies::factory()->create(), $user->email);

        $this->record($this->event($row, DeliveryStatusEnum::DELIVERED, CampaignEffectEventEnum::UNSUBSCRIBED));

        $this->assertFalse($this->marketingEnabled($user));
        $this->assertTrue($this->isOptedOut($here, $user->email));
        $this->assertFalse($this->isOptedOut($elsewhere, $user->email));
    }

    public function testABadSignatureDoesNothing(): void
    {
        $row = $this->sentRow();
        $user = $this->userOf($row);
        $routing = $this->routingFor($this->campaignOf($row), $user, $row);
        $routing['sig'] = str_repeat('0', strlen((string) $routing['sig']));

        $result = $this->record($this->eventWithRouting(
            routing: $routing,
            status: DeliveryStatusEnum::DELIVERED,
            effect: CampaignEffectEventEnum::COMPLAINED,
        ));

        $this->assertSame('Campaign routing does not verify, ignored', $result['message']);
        $this->assertTrue($this->marketingEnabled($user));
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
        $this->assertSame(0, CampaignEvent::query()->where('recipient_uuid', $row->uuid)->count());
    }

    public function testASignatureMadeWithTheAppKeyIsRejected(): void
    {
        $row = $this->sentRow();
        $user = $this->userOf($row);
        $campaign = $this->campaignOf($row);
        $routing = $this->routingFor($campaign, $user, $row);
        $routing['sig'] = hash_hmac(
            'sha256',
            implode('|', [$campaign->apps_id, $user->getId(), $campaign->uuid, $row->uuid]),
            (string) $this->tenant->key
        );

        $result = $this->record($this->eventWithRouting(
            routing: $routing,
            status: DeliveryStatusEnum::DELIVERED,
            effect: CampaignEffectEventEnum::COMPLAINED,
        ));

        $this->assertSame('Campaign routing does not verify, ignored', $result['message']);
        $this->assertTrue($this->marketingEnabled($user));
    }

    public function testAnEventValidlySignedForAnotherAppIsIgnored(): void
    {
        $row = $this->sentRow();
        $user = $this->userOf($row);
        $routing = $this->routingFor(
            $this->campaignOf($row),
            $user,
            $row,
            appsId: $this->tenant->getId() + 1000,
        );

        $result = $this->record($this->eventWithRouting(
            routing: $routing,
            status: DeliveryStatusEnum::DELIVERED,
            effect: CampaignEffectEventEnum::COMPLAINED,
        ));

        $this->assertSame('Campaign routing was signed for another app, ignored', $result['message']);
        $this->assertTrue($this->marketingEnabled($user));
        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $row->refresh()->status);
    }

    public function testABounceReplayedAfterAnAdminLiftedTheSuppressionDoesNotSwitchItBackOn(): void
    {
        $row = $this->sentRow();
        $user = $this->userOf($row);
        $occurredAt = Carbon::now()->subHour();
        $bounce = fn (string $eventId): CampaignProviderEvent => $this->event(
            row: $row,
            status: DeliveryStatusEnum::FAILED,
            effect: CampaignEffectEventEnum::FAILED,
            occurredAt: $occurredAt,
            eventId: $eventId,
        );

        $this->record($bounce('evt-first'));
        new LiftEmailSuppressionAction($this->tenant, $user->email)->execute();

        $this->record($bounce('evt-first'));
        $this->assertTrue($this->suppression($user)->is_deleted);

        $this->record($bounce('evt-new-id-old-time'));
        $this->assertTrue($this->suppression($user)->is_deleted);
        $this->assertSame(
            CampaignEventStateEnum::APPLIED,
            CampaignEvent::query()->where('provider_event_id', 'evt-new-id-old-time')->firstOrFail()->state
        );
    }

    public function testAnEventOlderThanTheUserTurningMarketingBackOnNeverTurnsItOff(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $user = $this->userOf($row);
        $this->muteMarketing($user);
        $this->enableMarketing($user);

        $this->record($this->event(
            row: $row,
            status: DeliveryStatusEnum::DELIVERED,
            effect: CampaignEffectEventEnum::UNSUBSCRIBED,
            occurredAt: Carbon::now()->subHour(),
        ));

        $this->assertTrue($this->marketingEnabled($user));

        $this->record($this->event(
            row: $row,
            status: DeliveryStatusEnum::DELIVERED,
            effect: CampaignEffectEventEnum::UNSUBSCRIBED,
            occurredAt: Carbon::now()->addMinute(),
        ));

        $this->assertFalse($this->marketingEnabled($user));
    }

    public function testAnEnabledSettingWithNoUpdatedAtDoesNotCountAsReEnabled(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $user = $this->userOf($row);
        $this->muteMarketing($user);
        $this->enableMarketing($user);
        UsersNotificationsSettings::query()
            ->toBase()
            ->where('users_id', $user->getId())
            ->update(['updated_at' => null]);

        $this->record($this->event($row, DeliveryStatusEnum::DELIVERED, CampaignEffectEventEnum::UNSUBSCRIBED));

        $this->assertFalse($this->marketingEnabled($user));
    }

    public function testAnUnsubscribeFromAUserWhoNoLongerExistsStillOptsOutTheAddress(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $campaign = $this->campaignOf($row);
        $person = $this->personWithEmail($this->sender, 'gone-user@example.test');
        $routing = CampaignRouting::variables(
            $campaign->apps_id,
            2000000000,
            $campaign->uuid,
            $row->uuid
        );

        $this->record($this->eventWithRouting(
            routing: $routing,
            status: DeliveryStatusEnum::DELIVERED,
            effect: CampaignEffectEventEnum::UNSUBSCRIBED,
            email: 'gone-user@example.test',
        ));

        $this->assertTrue($this->isOptedOut($person, 'gone-user@example.test'));
    }

    public function testAPermanentFailureStoresTheProviderMessageAsTheRowReason(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::UNCONFIRMED);

        $this->record($this->event(
            row: $row,
            status: DeliveryStatusEnum::FAILED,
            effect: CampaignEffectEventEnum::FAILED,
            message: 'mailbox unavailable',
        ));

        $this->assertSame('mailbox unavailable', $row->refresh()->reason);
    }

    public function testTheSweepLeavesAnEventThatReachedTheAttemptCap(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $capped = $this->pendingRecord(
            $this->event(
                row: $row,
                status: DeliveryStatusEnum::DELIVERED,
                effect: CampaignEffectEventEnum::UNSUBSCRIBED,
                eventId: 'evt-capped',
            ),
            $this->tenant->getId()
        );
        CampaignEvent::query()->toBase()->where('id', $capped->getKey())->update([
            'attempts' => 10,
            'updated_at' => Carbon::now()->subHours(2),
        ]);

        Artisan::call('kanvas:campaigns-apply-pending-events', ['--minutes' => 15]);

        $this->assertSame(CampaignEventStateEnum::PENDING, $capped->refresh()->state);
        $this->assertTrue($this->marketingEnabled($this->userOf($row)));
    }

    public function testTheSweepRetriesAnExhaustedEventOnceADayHasPassed(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $exhausted = $this->pendingRecord(
            $this->event(
                row: $row,
                status: DeliveryStatusEnum::DELIVERED,
                effect: CampaignEffectEventEnum::UNSUBSCRIBED,
                eventId: 'evt-exhausted',
            ),
            $this->tenant->getId()
        );
        CampaignEvent::query()->toBase()->where('id', $exhausted->getKey())->update([
            'attempts' => 10,
            'updated_at' => Carbon::now()->subHours(25),
        ]);

        Artisan::call('kanvas:campaigns-apply-pending-events', ['--minutes' => 15]);

        $this->assertSame(CampaignEventStateEnum::APPLIED, $exhausted->refresh()->state);
        $this->assertFalse($this->marketingEnabled($this->userOf($row)));
    }

    public function testAFailureBetweenRecordingAndApplyingLeavesPendingAndAWebhookRetryAppliesIt(): void
    {
        $row = $this->sentRow();
        $event = $this->event(
            row: $row,
            status: DeliveryStatusEnum::FAILED,
            effect: CampaignEffectEventEnum::FAILED,
            eventId: 'evt-crash',
        );
        $record = $this->pendingRecord($event, $this->tenant->getId() + 100000);
        $failed = false;

        try {
            new ApplyCampaignEventAction($record)->execute();
        } catch (ModelNotFoundException) {
            $failed = true;
        }

        $this->assertTrue($failed);
        $this->assertSame(CampaignEventStateEnum::PENDING, $record->refresh()->state);
        $this->assertSame(1, $record->attempts);

        CampaignEvent::query()->whereKey($record->getKey())->update(['apps_id' => $this->tenant->getId()]);

        $result = $this->record($event);

        $this->assertSame('applied', $result['effect']);
        $this->assertSame(CampaignEventStateEnum::APPLIED, $record->refresh()->state);
        $this->assertSame(2, $record->attempts);
        $this->assertNotNull($this->suppression($this->userOf($row)));
    }

    public function testTheSweepAppliesStalePendingEventsWithNoWebhookAndNoRecipientRow(): void
    {
        $row = $this->sentRow(CampaignRecipientStatusEnum::DELIVERED);
        $user = $this->userOf($row);
        $stale = $this->pendingRecord(
            $this->event(
                row: $row,
                status: DeliveryStatusEnum::DELIVERED,
                effect: CampaignEffectEventEnum::COMPLAINED,
                eventId: 'evt-stale',
            ),
            $this->tenant->getId()
        );
        $fresh = $this->pendingRecord(
            $this->event(
                row: $row,
                status: DeliveryStatusEnum::FAILED,
                effect: CampaignEffectEventEnum::FAILED,
                eventId: 'evt-fresh',
            ),
            $this->tenant->getId()
        );
        $this->backdate($stale, Carbon::now()->subHour());
        $this->pruneRow($row);

        Artisan::call('kanvas:campaigns-apply-pending-events', ['--minutes' => 15]);

        $this->assertSame(CampaignEventStateEnum::APPLIED, $stale->refresh()->state);
        $this->assertFalse($this->marketingEnabled($user));
        $this->assertSame(CampaignEventStateEnum::PENDING, $fresh->refresh()->state);
        $this->assertNull($this->suppression($user));
    }

    public function testEventRowsArePrunedAfterRetentionButOnlyWhenApplied(): void
    {
        $row = $this->sentRow();
        $make = fn (string $eventId, CampaignEventStateEnum $state, int $daysAgo): CampaignEvent => $this->aged(
            $this->pendingRecord(
                $this->event(
                    row: $row,
                    status: DeliveryStatusEnum::DELIVERED,
                    effect: CampaignEffectEventEnum::UNSUBSCRIBED,
                    eventId: $eventId,
                ),
                $this->tenant->getId()
            ),
            $state,
            $daysAgo
        );

        $oldApplied = $make('evt-old-applied', CampaignEventStateEnum::APPLIED, 200);
        $oldPending = $make('evt-old-pending', CampaignEventStateEnum::PENDING, 200);
        $recentApplied = $make('evt-recent-applied', CampaignEventStateEnum::APPLIED, 10);

        new PruneCampaignEventsAction()->execute();

        $this->assertNull(CampaignEvent::query()->find($oldApplied->getKey()));
        $this->assertNotNull(CampaignEvent::query()->find($oldPending->getKey()));
        $this->assertNotNull(CampaignEvent::query()->find($recentApplied->getKey()));
    }

    private function sentRow(
        CampaignRecipientStatusEnum $status = CampaignRecipientStatusEnum::SENT,
        ?Users $user = null,
    ): CampaignRecipient {
        $campaign = $this->userCampaign($this->tenant, $this->sender);

        return $this->userRow($campaign, $user ?? $this->member(), $status);
    }

    private function campaignOf(CampaignRecipient $row): Campaign
    {
        return Campaign::query()->findOrFail($row->lead_campaigns_id);
    }

    private function userOf(CampaignRecipient $row): Users
    {
        return Users::query()->findOrFail($row->recipient_id);
    }

    private function event(
        CampaignRecipient $row,
        DeliveryStatusEnum $status,
        ?CampaignEffectEventEnum $effect = null,
        ?Carbon $occurredAt = null,
        ?string $eventId = null,
        ?string $code = null,
        ?string $message = null,
    ): CampaignProviderEvent {
        $user = $this->userOf($row);

        return $this->eventWithRouting(
            routing: $this->routingFor($this->campaignOf($row), $user, $row),
            status: $status,
            effect: $effect,
            occurredAt: $occurredAt,
            eventId: $eventId,
            email: $user->email,
            code: $code,
            message: $message,
        );
    }

    private function eventWithRouting(
        array $routing,
        DeliveryStatusEnum $status,
        ?CampaignEffectEventEnum $effect = null,
        ?Carbon $occurredAt = null,
        ?string $eventId = null,
        string $email = 'someone@example.test',
        ?string $code = null,
        ?string $message = null,
    ): CampaignProviderEvent {
        return new CampaignProviderEvent(
            app: $this->tenant,
            provider: 'mailgun',
            providerEventId: $eventId ?? 'evt-' . Str::random(12),
            status: $status,
            variables: $routing,
            recipientEmail: $email,
            occurredAt: $occurredAt ?? Carbon::now(),
            effect: $effect,
            providerCode: $code,
            providerMessage: $message,
        );
    }

    private function record(CampaignProviderEvent $event): array
    {
        return new RecordCampaignProviderEventAction($event)->execute();
    }

    private function pendingRecord(CampaignProviderEvent $event, int $appsId): CampaignEvent
    {
        return CampaignEvent::query()->create([
            'apps_id' => $appsId,
            'provider' => $event->provider,
            'provider_event_id' => $event->providerEventId,
            'event' => $event->effect->value,
            'state' => CampaignEventStateEnum::PENDING,
            'recipient_uuid' => $event->variables['recipient_uuid'],
            'users_id' => $event->variables['user_id'],
            'occurred_at' => $event->occurredAt,
            'attempts' => 0,
            'payload' => [
                'app_id' => $event->variables['app_id'],
                'user_id' => $event->variables['user_id'],
                'campaign_uuid' => $event->variables['campaign_uuid'],
                'recipient_uuid' => $event->variables['recipient_uuid'],
                'email' => $event->recipientEmail,
                'event' => $event->effect->value,
                'occurred_at' => $event->occurredAt->toIso8601String(),
                'provider_code' => $event->providerCode,
                'provider_message' => $event->providerMessage,
            ],
        ]);
    }

    private function backdate(CampaignEvent $record, Carbon $at): void
    {
        CampaignEvent::query()->toBase()->where('id', $record->getKey())->update(['updated_at' => $at]);
    }

    private function aged(CampaignEvent $record, CampaignEventStateEnum $state, int $daysAgo): CampaignEvent
    {
        CampaignEvent::query()->toBase()->where('id', $record->getKey())->update([
            'state' => $state->value,
            'created_at' => Carbon::now()->subDays($daysAgo),
        ]);

        return $record->refresh();
    }

    private function suppression(Users $user): ?EmailSuppression
    {
        return EmailSuppression::query()
            ->where('apps_id', $this->tenant->getId())
            ->where('email', EmailSuppression::normalizeEmail($user->email))
            ->first();
    }

    private function marketingEnabled(Users $user): bool
    {
        $type = new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
        $setting = UsersNotificationsSettings::query()
            ->where('users_id', $user->getId())
            ->where('apps_id', $this->tenant->getId())
            ->where('notifications_types_id', $type->getId())
            ->first();

        return $setting === null || $setting->isEnable();
    }

    private function enableMarketing(Users $user): void
    {
        $type = new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        UsersNotificationsSettings::query()
            ->where('users_id', $user->getId())
            ->where('apps_id', $this->tenant->getId())
            ->where('notifications_types_id', $type->getId())
            ->update(['is_enabled' => 1, 'updated_at' => Carbon::now()]);
    }

    private function verdict(Users $user): ?AudienceSkipReasonEnum
    {
        $service = new UserCampaignAudienceService(
            app: $this->tenant,
            company: $this->sender,
            criteria: AudienceCriteria::from([]),
        );

        foreach ($service->chunks() as $members) {
            foreach ($members as $member) {
                if ($member->userId === $user->getId()) {
                    return $member->skipReason;
                }
            }
        }

        return null;
    }

    private function isOptedOut(People $person, string $email): bool
    {
        return ConsentGuard::isDestinationOptedOut($person->refresh(), $email, isEmail: true);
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
}
