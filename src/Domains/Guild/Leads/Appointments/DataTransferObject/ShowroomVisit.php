<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\DataTransferObject;

/**
 * The spec asks whether the customer came in, so a visit logged under another lead of the same
 * customer counts: the customer id matches first, the lead id second.
 */
final readonly class ShowroomVisit
{
    public function __construct(
        public ?string $customerId,
        public ?string $leadId,
    ) {
    }

    public function isSameVisitorAs(self $other): bool
    {
        return ($this->customerId !== null && $this->customerId === $other->customerId)
            || ($this->leadId !== null && $this->leadId === $other->leadId);
    }
}
