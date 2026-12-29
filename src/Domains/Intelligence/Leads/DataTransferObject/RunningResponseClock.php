<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Leads\Concerns\DescribesReportedLead;

/**
 * One lead that got its first message while its CRM still counts it as waiting.
 */
final readonly class RunningResponseClock
{
    use DescribesReportedLead;

    public function __construct(
        public Lead $lead,
        public ?Carbon $answeredAt,
        public string $answeredBy,
        public string $reason,
    ) {
    }

    /**
     * @return array<string, int|string> times on the dealer's clock
     */
    public function toArray(): array
    {
        return [
            'lead_id' => $this->lead->getId(),
            'name' => $this->leadName($this->lead),
            'dealer' => $this->lead->company->name,
            'answered_at' => $this->onDealersClock($this->lead, $this->answeredAt),
            'answered_by' => $this->answeredBy,
            'reason' => $this->reason,
        ];
    }
}
