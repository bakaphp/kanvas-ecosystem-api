<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

final class CampaignClaims
{
    public const int LEASE_SECONDS = 900;
    private const int CLAIM_ATTEMPTS = 3;

    private const array UNCLAIMED = [
        'status' => CampaignRecipientStatusEnum::PENDING->value,
        'claim_token' => null,
        'claimed_at' => null,
    ];

    public static function token(): string
    {
        return (string) Str::uuid();
    }

    public static function claim(Campaign $campaign, int $limit): Collection
    {
        $token = self::token();

        // An audience being written or the lease sweep can deadlock this update, and an uncaught deadlock ends the job.
        $claimed = DB::connection('crm')->transaction(
            fn (): int => CampaignRecipient::query()
                ->where('lead_campaigns_id', $campaign->getId())
                ->where('status', CampaignRecipientStatusEnum::PENDING->value)
                ->notDeleted()
                ->orderBy('id')
                ->limit($limit)
                ->update([
                    'status' => CampaignRecipientStatusEnum::SENDING->value,
                    'claim_token' => $token,
                    'claimed_at' => Carbon::now(),
                ]),
            attempts: self::CLAIM_ATTEMPTS
        );

        if ($claimed === 0) {
            return new Collection();
        }

        return CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->where('claim_token', $token)
            ->where('status', CampaignRecipientStatusEnum::SENDING->value)
            ->orderBy('id')
            ->get();
    }

    public static function release(Collection $claimed): int
    {
        if ($claimed->isEmpty()) {
            return 0;
        }

        return self::heldRows($claimed)->update(self::UNCLAIMED);
    }

    public static function settleIfStopped(Campaign $campaign, Collection $remaining): bool
    {
        return DB::connection('crm')->transaction(function () use ($campaign, $remaining): bool {
            $status = Campaign::query()
                ->whereKey($campaign->getId())
                ->lockForUpdate()
                ->value('status');

            if ($status === CampaignStatusEnum::SENDING->value) {
                return false;
            }

            if ($status !== CampaignStatusEnum::CANCELLED->value) {
                self::release($remaining);

                return true;
            }

            self::heldRows($remaining)->update([
                'status' => CampaignRecipientStatusEnum::SKIPPED->value,
                'reason' => CancelCampaignAction::CANCELLED_REASON,
            ]);

            return true;
        });
    }

    public static function expireLeases(): int
    {
        $cutoff = Carbon::now()->subSeconds(self::LEASE_SECONDS);
        $expired = fn (): Builder => CampaignRecipient::query()
            ->where('status', CampaignRecipientStatusEnum::SENDING->value)
            ->where('claimed_at', '<', $cutoff);

        $unattempted = $expired()->whereNull('attempted_at')->update(self::UNCLAIMED);

        $unconfirmed = $expired()
            ->whereNotNull('attempted_at')
            ->update(['status' => CampaignRecipientStatusEnum::UNCONFIRMED->value]);

        return $unattempted + $unconfirmed;
    }

    private static function heldRows(Collection $claimed): Builder
    {
        return CampaignRecipient::query()
            ->whereKey($claimed->modelKeys())
            ->whereIn('claim_token', $claimed->pluck('claim_token')->filter()->unique()->all())
            ->where('status', CampaignRecipientStatusEnum::SENDING->value);
    }
}
