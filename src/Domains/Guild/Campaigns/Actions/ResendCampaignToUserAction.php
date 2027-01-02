<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Delivery\UserCampaignDelivery;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Exceptions\CampaignContentMismatch;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Users\Models\Users;

class ResendCampaignToUserAction
{
    private const array RESENDABLE_STATUSES = [
        CampaignStatusEnum::SENDING,
        CampaignStatusEnum::SENT,
        CampaignStatusEnum::FAILED,
    ];

    private const array SETTLED_STATUSES = [
        CampaignRecipientStatusEnum::SENT,
        CampaignRecipientStatusEnum::DELIVERED,
        CampaignRecipientStatusEnum::OPENED,
        CampaignRecipientStatusEnum::FAILED,
        CampaignRecipientStatusEnum::SKIPPED,
        CampaignRecipientStatusEnum::UNCONFIRMED,
    ];

    public function __construct(
        private readonly Campaign $campaign,
        private readonly Users $user,
        private readonly Users $requestedBy,
    ) {
    }

    public function execute(): CampaignRecipient
    {
        $this->assertResendable();

        $delivery = new UserCampaignDelivery($this->campaign, isResend: true);
        $this->assertContentStillApproved($delivery);

        $latest = $this->latestRow();
        $reclaiming = $this->canReclaim($latest);
        $previousStatus = $latest->status;
        $recipient = $this->claimed($reclaiming ? $latest : $this->newAttempt($this->settledAttempt($latest)));
        $reason = $delivery->recheckVerdict($recipient, $this->user);

        if ($reason !== null) {
            throw new ValidationException('This user cannot be mailed again: ' . $reason->value . '.');
        }

        try {
            $this->persist($recipient, $reclaiming, $previousStatus);
        } catch (UniqueConstraintViolationException) {
            throw new ValidationException('A resend is already in progress for this user.');
        }

        $mismatch = null;

        try {
            $delivery->deliver(new Collection([$recipient]));
        } catch (CampaignContentMismatch $exception) {
            $recipient->advanceToWhileClaimed(
                CampaignRecipientStatusEnum::SKIPPED,
                CampaignApprovalReasonEnum::CONTENT_CHANGED->value
            );
            $mismatch = $exception;
        }

        new RecountCampaignTotalsAction($this->campaign)->execute();

        if ($mismatch !== null) {
            throw new ValidationException($mismatch->getMessage());
        }

        return $recipient->refresh();
    }

    private function assertResendable(): void
    {
        if ($this->campaign->recipient_type !== RecipientTypeEnum::USER
            || ! $this->isResendable($this->campaign->status)
            || ! $this->campaign->isApproved()) {
            throw new ValidationException('Only a user campaign that has been approved and started can be resent.');
        }

        if (isset($this->campaign->settings['sent_rows_pruned_at'])) {
            throw new ValidationException(
                'The recipient history of this campaign was pruned, so it can no longer be resent to a user.'
            );
        }
    }

    private function assertContentStillApproved(UserCampaignDelivery $delivery): void
    {
        try {
            $delivery->verifiedContent();
        } catch (CampaignContentMismatch $exception) {
            throw new ValidationException($exception->getMessage());
        }
    }

    private function latestRow(): CampaignRecipient
    {
        $latest = CampaignRecipient::query()
            ->where('lead_campaigns_id', $this->campaign->getId())
            ->where('recipient_type', RecipientTypeEnum::USER->value)
            ->where('recipient_id', $this->user->getId())
            ->notDeleted()
            ->orderByDesc('attempt')
            ->first();

        if ($latest === null) {
            throw new ValidationException('This user is not a recipient of the campaign.');
        }

        return $latest;
    }

    private function settledAttempt(CampaignRecipient $latest): int
    {
        if (! in_array($latest->status, array_column(self::SETTLED_STATUSES, 'value'), true)) {
            throw new ValidationException('A resend is already in progress for this user.');
        }

        return (int) $latest->attempt;
    }

    private function canReclaim(CampaignRecipient $latest): bool
    {
        if ($latest->attempted_at !== null) {
            return false;
        }

        if ($latest->status === CampaignRecipientStatusEnum::SENDING->value) {
            return $latest->claimed_at !== null
                && $latest->claimed_at->lt(Carbon::now()->subSeconds(CampaignClaims::LEASE_SECONDS));
        }

        return $latest->status === CampaignRecipientStatusEnum::PENDING->value
            && $this->campaign->status !== CampaignStatusEnum::SENDING->value;
    }

    private function claimed(CampaignRecipient $recipient): CampaignRecipient
    {
        $destination = Str::trimToNull($this->user->email);

        if ($destination === null) {
            throw new ValidationException('This user has no email address.');
        }

        $recipient->requested_by_users_id = $this->requestedBy->getId();
        $recipient->destination = $destination;
        $recipient->status = CampaignRecipientStatusEnum::SENDING->value;
        $recipient->claim_token = CampaignClaims::token();
        $recipient->claimed_at = Carbon::now();

        return $recipient;
    }

    /**
     * Under the campaign's lock, which a cancel takes too: a cancel that came first refuses the resend,
     * and one that comes after finds the row and skips it.
     */
    private function persist(CampaignRecipient $recipient, bool $reclaiming, string $previousStatus): void
    {
        DB::connection('crm')->transaction(function () use ($recipient, $reclaiming, $previousStatus): void {
            $status = Campaign::query()
                ->whereKey($this->campaign->getId())
                ->lockForUpdate()
                ->value('status');

            if (! $this->isResendable($status)) {
                throw new ValidationException('The campaign was stopped, so it can no longer be resent.');
            }

            if ($reclaiming) {
                $this->persistReclaim($recipient, $previousStatus);

                return;
            }

            $recipient->saveOrFail();
        });
    }

    private function isResendable(?string $status): bool
    {
        return in_array($status, array_column(self::RESENDABLE_STATUSES, 'value'), true);
    }

    private function persistReclaim(CampaignRecipient $recipient, string $previousStatus): void
    {
        $changes = $recipient->getDirty();

        $claimed = CampaignRecipient::query()
            ->whereKey($recipient->getKey())
            ->where('status', $previousStatus)
            ->where('claim_token', $recipient->getOriginal('claim_token'))
            ->whereNull('attempted_at')
            ->update($changes);

        if ($claimed !== 1) {
            throw new ValidationException('A resend is already in progress for this user.');
        }

        $recipient->syncOriginal();
    }

    private function newAttempt(int $latestAttempt): CampaignRecipient
    {
        $recipient = new CampaignRecipient();
        $recipient->apps_id = $this->campaign->apps_id;
        $recipient->companies_id = $this->campaign->companies_id;
        $recipient->lead_campaigns_id = $this->campaign->getId();
        $recipient->recipient_type = RecipientTypeEnum::USER;
        $recipient->recipient_id = $this->user->getId();
        $recipient->attempt = $latestAttempt + 1;

        return $recipient;
    }
}
