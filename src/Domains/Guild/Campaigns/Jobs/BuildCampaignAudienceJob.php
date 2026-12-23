<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Jobs;

use Baka\Traits\KanvasJobsTrait;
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

    public function handle(): void
    {
        $this->overwriteAppService($this->campaign->app);

        $campaign = $this->campaign->refresh();

        if ($campaign->status !== CampaignStatusEnum::BUILDING->value) {
            return;
        }

        $app = $campaign->app;
        $audience = new UserCampaignAudienceService(
            $app,
            $campaign->company,
            AudienceCriteria::from($this->criteria),
        );

        try {
            new UserCampaignGate($app)->assertWithinSizeCap($audience->preview()->eligible);
        } catch (ValidationException $exception) {
            $this->refuse($campaign, $exception->getMessage());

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

        return DB::connection('crm')->transaction(function () use ($campaign, $rows): bool {
            $status = Campaign::query()
                ->whereKey($campaign->getId())
                ->lockForUpdate()
                ->value('status');

            if ($status !== CampaignStatusEnum::BUILDING->value) {
                return false;
            }

            CampaignRecipient::query()->insertOrIgnore($rows);

            return true;
        });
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

        $changed = $this->leaveBuilding($campaign, [
            'total_recipients' => $pending,
            'skipped_count' => $skipped,
            'status' => CampaignStatusEnum::PENDING_APPROVAL->value,
        ]);

        if ($changed === 1) {
            CampaignAudienceBuilt::dispatch($campaign->refresh());
        }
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
        return Campaign::query()
            ->whereKey($campaign->getId())
            ->where('status', CampaignStatusEnum::BUILDING->value)
            ->update($changes);
    }
}
