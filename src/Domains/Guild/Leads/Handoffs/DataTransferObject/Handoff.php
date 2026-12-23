<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\DataTransferObject;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUrgencyEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * A request for a person on a lead. The app and the company are the lead's.
 */
final readonly class Handoff
{
    /**
     * @param Collection<int, Users> $managers
     * @param Collection<int, Users> $notified who the notification could reach when it was sent
     * @param CarbonInterface|null $scheduledFor the time agreed with the customer, for a specific timing
     */
    public function __construct(
        public Lead $lead,
        public string $handoffType,
        public Users $owner,
        public Collection $managers,
        public Collection $notified,
        public ?string $summary = null,
        public ?string $need = null,
        public HandoffUrgencyEnum $urgency = HandoffUrgencyEnum::NORMAL,
        public ?CarbonInterface $scheduledFor = null,
        public ?Message $message = null,
        public ?Agent $generatedBy = null,
    ) {
    }
}
