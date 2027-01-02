<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Delivery;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\Enums\AudienceSkipReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Exceptions\CampaignContentMismatch;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTransportUnavailable;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Guild\Campaigns\Services\UserCampaignAudienceService;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\CampaignHeartbeat;
use Kanvas\Guild\Campaigns\Support\CampaignTemplateContext;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Users\Models\Users;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

final class UserCampaignDelivery implements CampaignDelivery
{
    private const int TURN_WAIT_SECONDS = 60;

    private readonly Apps $app;
    private readonly Companies $company;
    private readonly UserCampaignAudienceService $audience;
    private ?NotificationTypes $marketingType = null;

    public function __construct(
        private readonly Campaign $campaign,
        private readonly bool $isResend = false,
    ) {
        $this->app = $campaign->app;
        $this->company = $campaign->company;
        $this->audience = new UserCampaignAudienceService(
            $this->app,
            $this->company,
            AudienceCriteria::from([]),
        );
    }

    /**
     * One batch at a time per app: two campaigns that check the frequency cap together would both find
     * the same user unmailed. The pace is per app too, so taking turns costs no speed.
     */
    public function deliver(Collection $claimed): int
    {
        if ($this->isResend) {
            return $this->deliverBatch($claimed);
        }

        try {
            return Cache::lock(self::turnKey($this->app), CampaignClaims::LEASE_SECONDS)->block(
                self::TURN_WAIT_SECONDS,
                fn (): int => $this->deliverBatch($claimed)
            );
        } catch (LockTimeoutException) {
            CampaignClaims::release($claimed);

            throw new CampaignTransportUnavailable(sent: 0);
        }
    }

    public static function turnKey(Apps $app): string
    {
        return 'user-campaign-turn:' . $app->getId();
    }

    private function deliverBatch(Collection $claimed): int
    {
        $content = $this->verifiedContent();
        $users = Users::query()->whereIn('id', $claimed->pluck('recipient_id')->all())->get()->keyBy('id');
        $verdicts = $this->audience->recheck(
            $this->destinationsByUser($claimed),
            withFrequencyCap: ! $this->isResend
        );
        $sent = 0;

        foreach ($claimed->values() as $position => $recipient) {
            CampaignHeartbeat::beat($this->campaign);

            if (! $this->isResend && CampaignClaims::settleIfStopped($this->campaign, $claimed->slice($position))) {
                break;
            }

            $userId = (int) $recipient->recipient_id;
            $reason = $this->skipReason($recipient, $users->get($userId), $verdicts);

            if ($reason !== null) {
                $recipient->advanceToWhileClaimed(CampaignRecipientStatusEnum::SKIPPED, $reason->value);

                continue;
            }

            try {
                $sent += $this->send($recipient, $users->get($userId), $content) ? 1 : 0;
            } catch (TransportExceptionInterface $e) {
                $recipient->advanceTo(CampaignRecipientStatusEnum::UNCONFIRMED);
                CampaignClaims::release($claimed->slice($position + 1));
                report($e);

                throw new CampaignTransportUnavailable($sent);
            }
        }

        return $sent;
    }

    public function recheckVerdict(CampaignRecipient $recipient, Users $user): ?AudienceSkipReasonEnum
    {
        $verdicts = $this->audience->recheck(
            [$user->getId() => (string) $recipient->destination],
            withFrequencyCap: false
        );

        return $this->skipReason($recipient, $user, $verdicts);
    }

    public function verifiedContent(): CampaignContent
    {
        try {
            $content = CampaignContent::load($this->campaign);
        } catch (ModelNotFoundException) {
            throw new CampaignContentMismatch('The campaign template is no longer available.');
        }

        if (! $content->matches($this->campaign)) {
            throw new CampaignContentMismatch('The campaign content changed after it was approved.');
        }

        return $content;
    }

    private function destinationsByUser(Collection $claimed): array
    {
        return $claimed
            ->filter(fn (CampaignRecipient $recipient): bool => $recipient->destination !== null)
            ->mapWithKeys(fn (CampaignRecipient $recipient): array => [
                (int) $recipient->recipient_id => $recipient->destination,
            ])
            ->all();
    }

    private function skipReason(
        CampaignRecipient $recipient,
        ?Users $user,
        array $verdicts
    ): ?AudienceSkipReasonEnum {
        if ($user === null) {
            return AudienceSkipReasonEnum::INACTIVE;
        }

        if ($recipient->destination === null) {
            return AudienceSkipReasonEnum::NO_EMAIL;
        }

        $userId = (int) $recipient->recipient_id;

        return array_key_exists($userId, $verdicts) ? $verdicts[$userId] : AudienceSkipReasonEnum::INACTIVE;
    }

    private function send(CampaignRecipient $recipient, Users $user, CampaignContent $content): bool
    {
        $notification = new CampaignNotification(
            marketingType: $this->marketingType(),
            company: $this->company,
            template: $content->body,
            parentTemplate: $content->parent,
            templateContext: CampaignTemplateContext::forUser($this->campaign, $user),
            subject: (string) $this->campaign->subject,
            destination: (string) $recipient->destination,
            campaignUuid: $this->campaign->uuid,
            recipientUuid: $recipient->uuid,
        );

        if ($notification->via($user) === []) {
            $recipient->advanceToWhileClaimed(
                CampaignRecipientStatusEnum::SKIPPED,
                AudienceSkipReasonEnum::MARKETING_DISABLED->value
            );

            return false;
        }

        try {
            if (! $recipient->markAttempted()) {
                return false;
            }

            $user->notifyNow($notification);
        } catch (TransportExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $recipient->advanceToWhileClaimed(CampaignRecipientStatusEnum::FAILED, substr($e->getMessage(), 0, 64));

            return false;
        }

        $recipient->advanceTo(CampaignRecipientStatusEnum::SENT);

        return true;
    }

    private function marketingType(): NotificationTypes
    {
        return $this->marketingType ??= new EnsureMarketingNotificationTypeAction($this->app)->execute();
    }
}
