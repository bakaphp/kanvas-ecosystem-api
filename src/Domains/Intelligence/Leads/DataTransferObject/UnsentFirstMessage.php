<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * One active lead that never got a first message.
 */
final readonly class UnsentFirstMessage
{
    /**
     * @param string $cameBy how the lead got in: `live pull`, `command`, or `no mark`
     * @param string $email whether there is an address to write to: `yes`, `no`, `opted out`
     * @param string $cell same, for a cell phone
     * @param bool $declined the agent read the lead and chose not to write
     * @param string $aiMode the AI mode at the hour the lead came in
     * @param bool $needsReview the system is why it was not sent, not the dealer's setup or a person
     * @param bool $configured the dealer sends first messages at all
     */
    public function __construct(
        public Lead $lead,
        public string $reason,
        public string $cameBy,
        public string $status,
        public string $reachOutStatus,
        public string $email,
        public string $cell,
        public string $channel,
        public string $salesperson,
        public string $followUp,
        public ?Carbon $crmCreatedAt,
        public string $aiMode,
        public bool $declined,
        public bool $needsReview,
        public bool $configured,
    ) {
    }

    /**
     * A lead the CRM had for over a day before it reached Kanvas: a "thanks for your inquiry" is late.
     */
    public function isOldInCrm(): bool
    {
        return $this->crmCreatedAt !== null
            && $this->crmCreatedAt->lt($this->lead->created_at->copy()->subDay());
    }

    /**
     * Whether a send to everyone may include it. Any other lead needs a person to name it.
     */
    public function isSafeToSendInBulk(): bool
    {
        return $this->configured
            && ! $this->declined
            && $this->crmCreatedAt !== null
            && ! $this->isOldInCrm();
    }

    /**
     * @return array<string, int|string|null> times on the dealer's clock
     */
    public function toArray(): array
    {
        return [
            'lead_id' => $this->lead->getId(),
            'name' => $this->lead->people?->name ?: trim($this->lead->firstname . ' ' . $this->lead->lastname),
            'dealer' => $this->lead->company->name,
            'source' => (string) $this->lead->source?->name,
            'in_kanvas' => $this->local($this->lead->created_at),
            'in_crm' => $this->local($this->crmCreatedAt) . ($this->isOldInCrm() ? ' OLD' : ''),
            'came_by' => $this->cameBy,
            'status' => $this->status,
            'reach_out' => $this->reachOutStatus,
            'email' => $this->email,
            'cell' => $this->cell,
            'channel' => $this->channel,
            'salesperson' => $this->salesperson,
            'follow_up' => $this->followUp,
            'ai_mode' => $this->aiMode,
            'reason' => $this->reason,
            'needs_review' => $this->needsReview,
        ];
    }

    private function local(?Carbon $at): string
    {
        return $at?->copy()->setTimezone($this->lead->company->getTimezoneOrUtc())->format('m-d H:i') ?? '-';
    }
}
