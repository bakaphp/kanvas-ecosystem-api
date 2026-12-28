<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Models;

use Baka\Casts\Json;
use Baka\Support\Number;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Approvals\Actions\CancelApprovalAction;
use Kanvas\Approvals\Contracts\DescribesApprovalDetailsInterface;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Approvals\Traits\HasApprovals;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Models\BaseModel;
use Override;

/**
 * A batch outreach send initiated by a manager (via Polly): the message, the channel, a snapshot of
 * the trait criteria that produced the audience, and the running result counts. Append-only history —
 * one row per batch — read back by the get_batch_history tool.
 *
 * @property int         $id
 * @property int         $apps_id
 * @property int         $companies_id
 * @property string      $uuid
 * @property int         $users_id
 * @property string      $channel
 * @property string      $message
 * @property string|null $template_name
 * @property bool        $is_important
 * @property list<string>|null $attachment_urls
 * @property array|null  $criteria
 * @property string      $status
 * @property Carbon|null $scheduled_at
 * @property int         $total_recipients
 * @property int         $sent_count
 * @property int         $failed_count
 * @property int         $skipped_count
 * @property int         $opened_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Campaign extends BaseModel implements DescribesApprovalDetailsInterface
{
    use HasApprovals;
    use UuidTrait;

    protected $table = 'lead_campaigns';
    protected $guarded = ['id'];

    #[Override]
    protected function casts(): array
    {
        return [
            'criteria' => Json::class,
            'attachment_urls' => Json::class,
            'settings' => Json::class,
            'recipient_type' => RecipientTypeEnum::class,
            'is_important' => 'boolean',
            'scheduled_at' => 'datetime',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
            'opened_count' => 'integer',
            'is_deleted' => 'boolean',
        ];
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class, 'lead_campaigns_id');
    }

    /**
     * A campaign of exactly this company. Not getByIdFromCompanyApp(): with an app key bound and no
     * branch, fromCompany() on a model widens to every company of the app, and every write on a
     * campaign (add, cancel, retry) must stay inside the company that owns it.
     */
    public static function ofCompany(mixed $id, Companies $company, Apps $app): ?self
    {
        // A cast would read "12abc" as campaign 12.
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return self::query()
            ->whereKey((int) $id)
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->notDeleted()
            ->first();
    }

    /**
     * The counts from the recipient rows, not from one run of the job: a retry or an append sends to
     * part of the list, and a count kept by that run alone would forget the rest.
     */
    public function syncCounts(): void
    {
        $this->forceFill($this->recipientTotals());
    }

    public function recipientTotals(): array
    {
        if (isset($this->settings['sent_rows_pruned_at'])) {
            return [
                'sent_count' => (int) $this->sent_count,
                'failed_count' => (int) $this->failed_count,
                'skipped_count' => (int) $this->skipped_count,
            ];
        }

        $byStatus = $this->recipientCountsByStatus();
        $count = fn (CampaignRecipientStatusEnum ...$statuses): int => array_sum(
            array_map(fn (CampaignRecipientStatusEnum $status): int => $byStatus[$status->value] ?? 0, $statuses)
        );

        return [
            'sent_count' => $count(
                CampaignRecipientStatusEnum::SENT,
                CampaignRecipientStatusEnum::DELIVERED,
                CampaignRecipientStatusEnum::OPENED,
            ),
            'failed_count' => $count(CampaignRecipientStatusEnum::FAILED),
            'skipped_count' => $count(CampaignRecipientStatusEnum::SKIPPED),
        ];
    }

    public function recipientCountsByStatus(): array
    {
        return $this->recipients()
            ->where('is_deleted', 0)
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * Nothing is left to send the pending recipients (the job never reached the queue, or died before
     * it could run). Filed failed with the reason, the campaign is one a retry can take; left
     * `scheduled` or `sending` it would wait forever. Only from those states, under the row lock: a
     * cancel or a finished run that committed first already settled the recipients.
     */
    public function failPendingRecipients(string $reason): void
    {
        $this->getConnection()->transaction(function () use ($reason): void {
            /** @var self $locked */
            $locked = self::query()->whereKey($this->getId())->lockForUpdate()->firstOrFail();
            $waiting = [CampaignStatusEnum::SCHEDULED->value, CampaignStatusEnum::SENDING->value];
            if (! in_array($locked->status, $waiting, true)) {
                return;
            }

            $locked->recipients()
                ->where('status', CampaignRecipientStatusEnum::PENDING->value)
                ->update(['status' => CampaignRecipientStatusEnum::FAILED->value, 'reason' => $reason]);

            $locked->recipients()
                ->where('status', CampaignRecipientStatusEnum::SENDING->value)
                ->whereNull('attempted_at')
                ->update([
                    'status' => CampaignRecipientStatusEnum::FAILED->value,
                    'reason' => $reason,
                    'claim_token' => null,
                    'claimed_at' => null,
                ]);

            $locked->syncCounts();
            $locked->status = CampaignStatusEnum::FAILED->value;
            $locked->saveOrFail();
        });
        $this->refresh();
    }

    public function recipientTypeValue(): string
    {
        return $this->recipient_type->value;
    }

    public function settingsJson(array $changes = []): string
    {
        return json_encode([...($this->settings ?? []), ...$changes]);
    }

    public function openApprovalRequest(): ?ApprovalRequest
    {
        // Leads and people campaigns never have one, and a list asks for this on every row.
        if ($this->recipient_type !== RecipientTypeEnum::USER || $this->approval_request_id === null) {
            return null;
        }

        $request = $this->pendingApproval(CampaignApprovalPolicyService::APPROVAL_TYPE);

        return $request !== null && $this->isAwaiting($request) ? $request : null;
    }

    /**
     * Only this request decides on the campaign. An edit leaves the ones before it without a say.
     */
    public function isAwaiting(ApprovalRequest $request): bool
    {
        return (int) $this->approval_request_id === (int) $request->getId();
    }

    public function withdrawReplacedApprovals(): void
    {
        foreach ($this->pendingApprovals(CampaignApprovalPolicyService::APPROVAL_TYPE) as $request) {
            if (! $this->isAwaiting($request)) {
                new CancelApprovalAction($request, 'The campaign was edited')->execute();
            }
        }
    }

    public function ctaUrl(): ?string
    {
        return $this->settings['cta_url'] ?? null;
    }

    public function ctaLabel(): ?string
    {
        return $this->settings['cta_label'] ?? null;
    }

    public function preheader(): ?string
    {
        return $this->settings['preheader'] ?? null;
    }

    /**
     * Why it stopped before sending, or why nobody could be asked to approve it.
     */
    public function problem(): ?string
    {
        return $this->settings['audience_error'] ?? $this->settings['approval_error'] ?? null;
    }

    public function getNameAttribute(): ?string
    {
        return $this->subject ?? $this->template_name;
    }

    public function approvalDetails(): array
    {
        return [
            'party' => Number::format($this->total_recipients) . ' recipients'
                . ($this->template_name !== null ? ' · ' . $this->template_name : ''),
            'amount' => null,
            'currency' => null,
            'due_date' => $this->scheduled_at?->toDateString(),
        ];
    }

    protected static function approvalUsesLifecycleTriggers(): bool
    {
        return false;
    }
}
