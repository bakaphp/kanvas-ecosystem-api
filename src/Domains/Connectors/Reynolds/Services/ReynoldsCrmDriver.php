<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Reynolds\Services;

use Baka\Contracts\CompanyInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Reynolds\Enums\ConfigurationEnum;
use Kanvas\Connectors\Reynolds\Enums\CustomFieldEnum;
use Kanvas\Connectors\SalesAssist\Contracts\CrmLeadDriver;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCatalogRef;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCustomer;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmLeadInfo;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmSalesperson;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\Enums\CrmTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;

class ReynoldsCrmDriver implements CrmLeadDriver
{
    public function type(): CrmTypeEnum
    {
        return CrmTypeEnum::REYNOLDS;
    }

    public function isConfigured(CompanyInterface $company): bool
    {
        return $company->get(ConfigurationEnum::REYNOLDS_DEALER_NUMBER->value) !== null;
    }

    public function canCreate(): bool
    {
        return true;
    }

    public function clientIdField(): string
    {
        return CustomFieldEnum::CLIENT_ID->value;
    }

    public function leadIdField(): string
    {
        return CustomFieldEnum::PROSPECT_ID->value;
    }

    /**
     * R&R calls a live prospect "Open"; the catalog and the company's active-status mapping call it "Active".
     */
    public function resolveStatusName(?string $crmStatus): ?string
    {
        return $crmStatus === 'Open' ? 'Active' : $crmStatus;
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

    public function resolveOwnerId(?CrmSalesperson $salesperson, Companies $company): ?int
    {
        return SalespersonResolver::resolveUserId($salesperson?->name, $company);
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

    /**
     * Only the language. Consent is not stored as custom fields: an opt-out lives on the contacts it
     * silences, and the webhook keeps writing the consent fields the push back to Reynolds reads.
     */
    public function customerCustomFields(CrmCustomer $customer): array
    {
        return array_filter(
            [CustomFieldEnum::LANGUAGE->value => $customer->language],
            fn (mixed $value): bool => $value !== null && $value !== ''
        );
    }

    /**
     * The type and status names the webhook keeps on a lead it creates, so a lead made here looks the
     * same to everything that reads them. The CRM's source is not copied into REYNOLDS_PROVIDER_NAME: the
     * webhook fills that from a provider vocabulary the CRM's source names do not follow.
     */
    public function leadCustomFields(CrmLeadInfo $lead): array
    {
        return array_filter(
            [
                CustomFieldEnum::PROSPECT_TYPE->value => $lead->type?->name,
                CustomFieldEnum::PROSPECT_STATUS_TYPE->value => $lead->status,
            ],
            fn (mixed $value): bool => $value !== null && $value !== ''
        );
    }
}
