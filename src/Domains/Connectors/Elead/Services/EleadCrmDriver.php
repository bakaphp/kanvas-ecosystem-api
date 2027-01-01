<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Services;

use Baka\Contracts\CompanyInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\SalesAssist\Contracts\CrmLeadDriver;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCatalogRef;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCustomer;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmLeadInfo;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmSalesperson;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\Enums\CrmTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;

/**
 * eLead only links: it finds the people and lead the page's ids (lPID, lDID) or the customer's name and
 * contacts point at, updates them and stores the ids, and never creates. The eLead pull locks a lead on
 * ELEAD_OPPORTUNITY_ID, which the page does not have, so it and this sync do not exclude each other; with
 * nothing created the worst case is the last write winning on a lead.
 */
class EleadCrmDriver implements CrmLeadDriver
{
    public function type(): CrmTypeEnum
    {
        return CrmTypeEnum::ELEAD;
    }

    public function isConfigured(CompanyInterface $company): bool
    {
        return ! empty($company->get(CustomFieldEnum::COMPANY->value));
    }

    public function canCreate(): bool
    {
        return false;
    }

    public function clientIdField(): string
    {
        return CustomFieldEnum::PERSON_ID->value;
    }

    public function leadIdField(): string
    {
        return CustomFieldEnum::LEAD_ID->value;
    }

    public function resolveStatusName(?string $crmStatus): ?string
    {
        return $crmStatus;
    }

    public function usesSharedStatuses(): bool
    {
        return false;
    }

    public function keepsPulledTypeAndSource(): bool
    {
        return false;
    }

    public function resolveTypeName(?CrmCatalogRef $type): ?string
    {
        return $type?->name;
    }

    public function sourceDescription(?CrmCatalogRef $source): ?string
    {
        return null;
    }

    /**
     * shortcut: the page's salesperson is not read yet, so the owner is never changed; resolve it once its
     * format on the page is known.
     */
    public function resolveOwnerId(?CrmSalesperson $salesperson, Companies $company): ?int
    {
        return null;
    }

    public function fallbackOwnerId(Users $user): ?int
    {
        return null;
    }

    public function pullThatAnnounces(Lead $lead, Users $user): ?ShouldQueue
    {
        return null;
    }

    public function applyDetails(Lead $lead, CrmLeadSync $data, bool $isNewLead): array
    {
        return [];
    }

    public function customerCustomFields(CrmCustomer $customer): array
    {
        return [];
    }

    public function leadCustomFields(CrmLeadInfo $lead): array
    {
        return [];
    }
}
