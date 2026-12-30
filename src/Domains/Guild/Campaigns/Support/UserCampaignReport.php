<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

final class UserCampaignReport
{
    private const int SAMPLE_SIZE = 25;
    private const array SETTINGS_REPORTED = ['audience_error', 'approval_error', 'finished_at'];

    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public function toArray(): array
    {
        $settings = $this->campaign->settings ?? [];
        $byStatus = $settings['totals_by_status']
            ?? $this->campaign->recipientCountsByStatus();

        return [
            'rows_by_status' => $byStatus,
            'skip_reasons' => $this->reasonsFor(CampaignRecipientStatusEnum::SKIPPED),
            'failure_reasons' => $this->reasonsFor(CampaignRecipientStatusEnum::FAILED),
            'unconfirmed_rows' => (int) ($byStatus[CampaignRecipientStatusEnum::UNCONFIRMED->value] ?? 0),
            'unconfirmed_sample' => $this->unconfirmedSample(),
            'mailgun_tag' => 'campaign-' . $this->campaign->uuid,
            'problem_recipients_sample' => $this->problemSample(),
            'detail' => array_intersect_key($settings, array_flip(self::SETTINGS_REPORTED)),
        ];
    }

    public function reasonsFor(CampaignRecipientStatusEnum $status): array
    {
        return $this->rows()
            ->where('status', $status->value)
            ->whereNotNull('reason')
            ->selectRaw('reason, COUNT(*) AS total')
            ->groupBy('reason')
            ->pluck('total', 'reason')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    private function unconfirmedSample(): array
    {
        return $this->rows()
            ->where('status', CampaignRecipientStatusEnum::UNCONFIRMED->value)
            ->limit(self::SAMPLE_SIZE)
            ->pluck('recipient_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function problemSample(): array
    {
        return $this->rows()
            ->whereIn('status', [
                CampaignRecipientStatusEnum::FAILED->value,
                CampaignRecipientStatusEnum::SKIPPED->value,
            ])
            ->limit(self::SAMPLE_SIZE)
            ->get(['recipient_id', 'status', 'reason'])
            ->map(fn (CampaignRecipient $row): array => [
                'user_id' => (int) $row->recipient_id,
                'status' => $row->status,
                'reason' => $row->reason,
            ])
            ->all();
    }

    private function rows(): HasMany
    {
        return $this->campaign->recipients()->notDeleted();
    }
}
