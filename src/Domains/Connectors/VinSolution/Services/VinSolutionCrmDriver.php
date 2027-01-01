<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Baka\Contracts\CompanyInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Contracts\CrmLeadDriver;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCatalogRef;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCustomer;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmLeadInfo;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmSalesperson;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\Enums\CrmTypeEnum;
use Kanvas\Connectors\VinSolution\Actions\ApplyPageDetailsAction;
use Kanvas\Connectors\VinSolution\DataTransferObject\Lead;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Jobs\PullLeadCreatedFromPageJob;
use Kanvas\Guild\Leads\Models\Lead as LeadModel;
use Kanvas\Users\Models\Users;

/**
 * The page gives the customer, the lead and part of its details; the VinSolutions pull that follows brings
 * the rest and has the last word. Every name here is the one that pull writes, so it updates this lead
 * and its catalog rows instead of adding others.
 */
class VinSolutionCrmDriver implements CrmLeadDriver
{
    /**
     * VinSolutions' lead types by id, in the order its API lists them. The page writes some of them
     * differently ("Referral").
     */
    private const array TYPE_NAMES = [
        1 => 'INTERNET',
        2 => 'WALK_IN',
        3 => 'PHONE',
        4 => 'IMPORT',
        5 => 'PARTS_ORDER',
        6 => 'SERVICE',
        7 => 'WEBSITE_CHAT',
        8 => 'WHOLESALE',
        9 => 'REFERRAL',
        10 => 'PREVIOUS_CUSTOMER',
    ];

    public function type(): CrmTypeEnum
    {
        return CrmTypeEnum::VINSOLUTIONS;
    }

    public function isConfigured(CompanyInterface $company): bool
    {
        return ! empty($company->get(CustomFieldEnum::COMPANY->value));
    }

    public function canCreate(): bool
    {
        return true;
    }

    public function clientIdField(): string
    {
        return CustomFieldEnum::CONTACT->value;
    }

    public function leadIdField(): string
    {
        return CustomFieldEnum::LEADS->value;
    }

    /**
     * The page writes the status in capitals (ACTIVE), the pull as VinSolutions' API does (Active).
     */
    public function resolveStatusName(?string $crmStatus): ?string
    {
        return $crmStatus === null ? null : ucwords(strtolower($crmStatus));
    }

    public function usesSharedStatuses(): bool
    {
        return true;
    }

    public function keepsPulledTypeAndSource(): bool
    {
        return true;
    }

    public function resolveTypeName(?CrmCatalogRef $type): ?string
    {
        if ($type === null) {
            return null;
        }

        return self::TYPE_NAMES[$type->id] ?? strtoupper((string) $type->name);
    }

    /**
     * The push back to VinSolutions reads a source's description as its VinSolutions id.
     */
    public function sourceDescription(?CrmCatalogRef $source): ?string
    {
        return $source?->id;
    }

    /**
     * The page has no salesperson name, only their VinSolutions user id.
     */
    public function resolveOwnerId(?CrmSalesperson $salesperson, Companies $company): ?int
    {
        return Lead::resolveDealerTeamUserId($company, $salesperson?->id);
    }

    /**
     * The rep who opened the lead, as in the pull.
     */
    public function fallbackOwnerId(Users $user): int
    {
        return $user->getId();
    }

    public function pullThatAnnounces(LeadModel $lead, Users $user): ShouldQueue
    {
        return new PullLeadCreatedFromPageJob($lead, $user);
    }

    public function applyDetails(LeadModel $lead, CrmLeadSync $data, bool $isNewLead): array
    {
        return new ApplyPageDetailsAction(
            $lead,
            $data,
            $this,
            $isNewLead
        )->execute();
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
