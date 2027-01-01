<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Contracts;

use Baka\Contracts\CompanyInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCatalogRef;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCustomer;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmLeadInfo;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmSalesperson;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\Enums\CrmTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;

/**
 * What differs between CRMs in a lead sync. The tree, the people search, contacts, address,
 * participants and followers are the same for every CRM and live in the sync actions, not here.
 */
interface CrmLeadDriver
{
    public function type(): CrmTypeEnum;

    public function isConfigured(CompanyInterface $company): bool;

    /**
     * Whether the sync may create what it does not find: the people, the lead, a participant's people
     * and lead type, source or status rows. A CRM that cannot only links and updates what already exists.
     */
    public function canCreate(): bool;

    /**
     * Custom field on the people that holds the CRM's customer id. Null for a CRM that only has a
     * lead id, which skips the lookup by client id.
     */
    public function clientIdField(): ?string;

    /**
     * Custom field on the lead that holds the CRM's own lead id.
     */
    public function leadIdField(): string;

    /**
     * The status name the company's catalog and its active-status mapping use for what the CRM calls
     * `$crmStatus`.
     */
    public function resolveStatusName(?string $crmStatus): ?string;

    /**
     * Whether a status is looked up among the shared rows too before the company gets one of its own.
     * True for a CRM whose pull already files its leads under the shared rows.
     */
    public function usesSharedStatuses(): bool;

    /**
     * Whether a lead already linked to this CRM keeps its type and source. True for a CRM whose pull files them
     * from more than the page shows, so each opening of the page would take that back.
     */
    public function keepsPulledTypeAndSource(): bool;

    /**
     * The type name the company's catalog uses for the CRM's type.
     */
    public function resolveTypeName(?CrmCatalogRef $type): ?string;

    /**
     * What a source this sync creates keeps as its description. Null keeps the default, its name.
     */
    public function sourceDescription(?CrmCatalogRef $source): ?string;

    public function resolveOwnerId(?CrmSalesperson $salesperson, Companies $company): ?int;

    /**
     * Who owns a lead being created when no user matches its salesperson. Null refuses the create.
     */
    public function fallbackOwnerId(Users $user): ?int;

    /**
     * The pull that announces a created lead as new, for a CRM whose pull brings what the first message
     * is written from, such as the vehicle. It is queued as a fallback: whichever pull runs first
     * announces. Null when this sync announces the lead itself.
     */
    public function pullThatAnnounces(Lead $lead, Users $user): ?ShouldQueue;

    /**
     * Saves what the CRM's page shows beyond the customer and the lead itself (vehicle, trade-in, co-buyer).
     * The lead is already saved: a detail that fails is a warning, never an exception.
     *
     * @return list<array{code: string, field: string}> warnings
     */
    public function applyDetails(Lead $lead, CrmLeadSync $data, bool $isNewLead): array;

    /**
     * @return array<string, mixed> custom fields to set on the people
     */
    public function customerCustomFields(CrmCustomer $customer): array;

    /**
     * @return array<string, mixed> custom fields to set on the lead
     */
    public function leadCustomFields(CrmLeadInfo $lead): array;
}
