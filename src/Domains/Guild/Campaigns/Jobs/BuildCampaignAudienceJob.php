<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Events\CampaignAudienceBuilt;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Services\UserCampaignAudienceService;
use Kanvas\Guild\Campaigns\Support\AudienceMember;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;
use Ramsey\Uuid\Uuid;
use Throwable;

class BuildCampaignAudienceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $timeout = 3600;
    public int $tries = 3;
    public int $backoff = 60;

    public function __construct(
        public readonly Campaign $campaign,
        public readonly array $criteria,
    ) {
        $this->onQueue('campaigns');
    }

    /**
     * Files the campaign as failed when the job cannot be queued; nothing else picks up one left `building`.
     */
    public static function start(Campaign $campaign, array $criteria): void
    {
        try {
            self::dispatch($campaign, $criteria);
        } catch (Throwable $exception) {
            new self($campaign, $criteria)->failed($exception);

            throw $exception;
        }
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->campaign->app);

        $campaign = $this->campaign->refresh();

        if (! $this->isStillWanted($campaign)) {
            return;
        }

        $app = $campaign->app;
        $audience = new UserCampaignAudienceService(
            $app,
            $campaign->company,
            AudienceCriteria::from($this->criteria),
        );

        if ($this->refusedForSize($campaign, $audience->preview()->eligible)
            || ! $this->clearInterruptedBuild($campaign)) {
            return;
        }

        foreach ($audience->chunks(createMarketingType: true) as $members) {
            if (! $this->writeRows($campaign, $members)) {
                return;
            }
        }

        $this->completeBuild($campaign);
    }

    public function failed(Throwable $exception): void
    {
        $this->leaveBuilding($this->campaign, [
            'settings' => $this->campaign->settingsJson([
                'audience_error' => 'build_failed',
                'finished_at' => now()->toIso8601String(),
            ]),
            'status' => CampaignStatusEnum::FAILED->value,
        ]);
    }

    /**
     * A retry starts from no rows: what an interrupted try wrote may name people who left the audience or
     * an address they no longer use. Nothing was sent while the campaign was still building.
     */
    private function clearInterruptedBuild(Campaign $campaign): bool
    {
        return $this->whileWanted(
            $campaign,
            static fn (): int => CampaignRecipient::query()
                ->where('lead_campaigns_id', $campaign->getId())
                ->toBase()
                ->delete()
        );
    }

    private function writeRows(Campaign $campaign, array $members): bool
    {
        $now = now();
        $rows = array_map(
            fn (AudienceMember $member): array => [
                'apps_id' => $campaign->apps_id,
                'companies_id' => $campaign->companies_id,
                'uuid' => Uuid::uuid4()->toString(),
                'lead_campaigns_id' => $campaign->getId(),
                'recipient_type' => RecipientTypeEnum::USER->value,
                'recipient_id' => $member->userId,
                'status' => $member->isEligible()
                    ? CampaignRecipientStatusEnum::PENDING->value
                    : CampaignRecipientStatusEnum::SKIPPED->value,
                'reason' => $member->skipReason?->value,
                'destination' => $member->isEligible() ? $member->email : null,
                'attempt' => 1,
                'is_deleted' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $members
        );

        return $this->whileWanted(
            $campaign,
            static fn (): int => CampaignRecipient::query()->insertOrIgnore($rows)
        );
    }

    private function whileWanted(Campaign $campaign, Closure $write): bool
    {
        return DB::connection('crm')->transaction(function () use ($campaign, $write): bool {
            $current = Campaign::query()
                ->whereKey($campaign->getId())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->isStillWanted($current)) {
                return false;
            }

            $write();

            return true;
        });
    }

    /**
     * An edit can put the campaign back to `building` with other filters; a late run of the job for the old
     * ones must not add their users to it, nor finish or fail the new build.
     */
    private function isStillWanted(Campaign $campaign): bool
    {
        return $campaign->status === CampaignStatusEnum::BUILDING->value
            && ($campaign->criteria === null
                || AudienceCriteria::from($campaign->criteria)->equals(AudienceCriteria::from($this->criteria)));
    }

    private function completeBuild(Campaign $campaign): void
    {
        $rows = CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId());

        $pending = (clone $rows)->where('status', CampaignRecipientStatusEnum::PENDING->value)->count();
        $skipped = (clone $rows)->where('status', CampaignRecipientStatusEnum::SKIPPED->value)->count();

        if ($pending === 0) {
            $this->refuse($campaign, 'empty', ['total_recipients' => 0, 'skipped_count' => $skipped]);

            return;
        }

        // Counted again on the rows themselves: people can register between the preview and the build.
        if ($this->refusedForSize($campaign, $pending)) {
            return;
        }

        $changed = $this->leaveBuilding($campaign, [
            'total_recipients' => $pending,
            'skipped_count' => $skipped,
            'status' => CampaignStatusEnum::PENDING_APPROVAL->value,
        ]);

        if ($changed === 1) {
            CampaignAudienceBuilt::dispatch($campaign->refresh());
        }
    }

    private function refusedForSize(Campaign $campaign, int $eligible): bool
    {
        try {
            new UserCampaignGate($campaign->app)->assertWithinSizeCap($eligible);
        } catch (ValidationException $exception) {
            $this->refuse($campaign, $exception->getMessage());

            return true;
        }

        return false;
    }

    private function refuse(Campaign $campaign, string $message, array $counts = []): void
    {
        $this->leaveBuilding($campaign, [
            ...$counts,
            'settings' => $campaign->settingsJson([
                'audience_error' => $message,
                'finished_at' => now()->toIso8601String(),
            ]),
            'status' => CampaignStatusEnum::CANCELLED->value,
        ]);
    }

    private function leaveBuilding(Campaign $campaign, array $changes): int
    {
        if (! $this->isStillWanted($campaign->refresh())) {
            return 0;
        }

        return Campaign::query()
            ->whereKey($campaign->getId())
            ->where('status', CampaignStatusEnum::BUILDING->value)
            ->update($changes);
    }
}
