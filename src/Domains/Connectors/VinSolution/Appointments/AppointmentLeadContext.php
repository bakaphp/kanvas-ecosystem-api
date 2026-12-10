<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Appointments;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Services\LeadUserService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * The VinSolutions ids a CarDashboard call on a lead needs. A lead missing any of them is not fully
 * linked to VinSolutions, so resolving it throws and no caller checks for null.
 */
final readonly class AppointmentLeadContext
{
    public function __construct(
        public string $dealerId,
        public string $leadId,
        public string $customerId,
        public string $assignedUserId,
        public UserInterface $assignedUser,
    ) {
    }

    public static function fromLead(Lead $lead): self
    {
        $company = $lead->company;
        $assignedUser = LeadUserService::resolve($lead);
        $assignedUserId = $assignedUser?->get(ConfigurationEnum::getUserKey($company, $assignedUser));

        return new self(
            dealerId: Str::trimToNull((string) $company->get(ConfigurationEnum::COMPANY->value))
                ?? throw new ValidationException('Company is not linked to a VinSolutions dealer'),
            leadId: Str::trimToNull((string) $lead->get(CustomFieldEnum::LEADS->value))
                ?? throw new ValidationException('Lead does not have a VinSolutions lead id'),
            customerId: Str::trimToNull((string) $lead->people?->get(CustomFieldEnum::CONTACT->value))
                ?? throw new ValidationException('Lead people is not linked to a VinSolutions contact'),
            assignedUserId: Str::trimToNull((string) $assignedUserId)
                ?? throw new ValidationException('Lead has no VinSolutions assigned user'),
            assignedUser: $assignedUser,
        );
    }
}
