<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Users\Models\Users;
use Override;

class CampaignRecipient extends BaseModel
{
    use UuidTrait;

    protected $table = 'lead_campaign_recipients';
    protected $guarded = ['id'];

    #[Override]
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'opened_at' => 'datetime',
            'claimed_at' => 'datetime',
            'attempted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'recipient_type' => RecipientTypeEnum::class,
            'attempt' => 'integer',
            'open_count' => 'integer',
            'attachment_urls' => Json::class,
            'variables' => Json::class,
            'is_deleted' => 'boolean',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'lead_campaigns_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'leads_id');
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'peoples_id');
    }

    public function recipientUser(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'recipient_users_id');
    }

    public function scopeVisibleToViewer(Builder $query): Builder
    {
        $viewer = auth()->user();
        if ($viewer instanceof Users && $viewer->isAdmin()) {
            return $query;
        }

        return $query->where(
            fn (Builder $query) => $query
                ->whereNull('recipient_type')
                ->orWhere('recipient_type', '!=', RecipientTypeEnum::USER->value)
        );
    }

    public function markAttempted(): bool
    {
        $attemptedAt = Carbon::now();

        $marked = self::query()
            ->whereKey($this->getKey())
            ->where('claim_token', $this->claim_token)
            ->where('status', CampaignRecipientStatusEnum::SENDING->value)
            ->whereNull('attempted_at')
            ->update(['attempted_at' => $attemptedAt]) === 1;

        if ($marked) {
            $this->forceFill(['attempted_at' => $attemptedAt])->syncOriginalAttributes(['attempted_at']);
        }

        return $marked;
    }

    public function advanceToWhileClaimed(CampaignRecipientStatusEnum $next, ?string $reason = null): bool
    {
        return $this->advance($next, $reason, claimed: true);
    }

    public function advanceTo(CampaignRecipientStatusEnum $next, ?string $reason = null): bool
    {
        return $this->advance($next, $reason, claimed: false);
    }

    private function advance(CampaignRecipientStatusEnum $next, ?string $reason, bool $claimed): bool
    {
        $updates = ['status' => $next->value];
        if ($reason !== null) {
            $updates['reason'] = $reason;
        }
        if ($next === CampaignRecipientStatusEnum::DELIVERED) {
            $updates['delivered_at'] = Carbon::now();
        }

        $advanced = self::query()
            ->whereKey($this->getKey())
            ->whereIn('status', $next->statusesThatCanAdvanceToThis())
            ->when(
                $claimed,
                fn (Builder $query) => $query->where('claim_token', $this->claim_token)
            )
            ->update($updates) > 0;

        if ($advanced) {
            $this->forceFill($updates)->syncOriginalAttributes(array_keys($updates));
        }

        if (in_array($next, [CampaignRecipientStatusEnum::SENT, CampaignRecipientStatusEnum::DELIVERED], true)) {
            $this->stampSentAt();
        }

        return $advanced;
    }

    private function stampSentAt(): void
    {
        $sentAt = Carbon::now();

        $stamped = self::query()
            ->whereKey($this->getKey())
            ->whereNull('sent_at')
            ->update(['sent_at' => $sentAt]) === 1;

        if ($stamped) {
            $this->forceFill(['sent_at' => $sentAt])->syncOriginalAttributes(['sent_at']);
        }
    }

    /**
     * The campaign's shared files first, then this recipient's own, each URL once.
     *
     * @param list<string> $sharedUrls
     * @return list<string>
     */
    public static function mergeAttachmentUrls(array $sharedUrls, array $ownUrls): array
    {
        return array_values(array_unique([...$sharedUrls, ...$ownUrls]));
    }

    /**
     * A new, unsaved PENDING slot for a campaign — the field assignment every recipient-creation
     * site shares (CreateBatchCampaignAction, AddRecipientsToCampaignAction). Exactly one of
     * $leadId / $peopleId is expected to be non-null; the caller decides which.
     *
     * @param list<string> $attachmentUrls
     * @param array<string, mixed> $variables
     */
    public static function pending(
        Campaign $campaign,
        ?int $leadId,
        ?int $peopleId,
        array $attachmentUrls = [],
        array $variables = [],
    ): self {
        $recipient = new self();
        $recipient->apps_id = $campaign->apps_id;
        $recipient->companies_id = $campaign->companies_id;
        $recipient->lead_campaigns_id = $campaign->getId();
        $recipient->leads_id = $leadId;
        $recipient->peoples_id = $peopleId;
        $recipient->recipient_type = match (true) {
            $leadId !== null => RecipientTypeEnum::LEAD,
            $peopleId !== null => RecipientTypeEnum::PEOPLE,
            default => null,
        };
        $recipient->recipient_id = $leadId ?? $peopleId;
        $recipient->status = CampaignRecipientStatusEnum::PENDING->value;
        $recipient->attachment_urls = $attachmentUrls !== [] ? $attachmentUrls : null;
        $recipient->variables = $variables !== [] ? $variables : null;

        return $recipient;
    }
}
