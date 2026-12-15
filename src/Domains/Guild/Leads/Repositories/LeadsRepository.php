<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Repositories;

use Baka\Contracts\CompanyInterface;
use Baka\Enums\StateEnums;
use Baka\Traits\SearchableTrait;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadReceiver;
use Override;

class LeadsRepository
{
    use SearchableTrait;

    #[Override]
    public static function getModel(): Model
    {
        return new Lead();
    }

    /**
    * @psalm-suppress MixedReturnStatement
    */
    public static function getDefaultReceiver(CompaniesBranches $branch): LeadReceiver
    {
        return LeadReceiver::where('companies_branches_id', $branch->getId())
                    ->where('is_default', StateEnums::YES->getValue())
                    ->firstOrFail();
    }

    private static function leadsForPeople(People $people): Builder
    {
        return Lead::fromApp($people->app)
                    ->fromCompany($people->company)
                    ->notDeleted()
                    ->where('people_id', $people->id);
    }

    public static function getPastOpportunities(Lead $lead): Builder
    {
        if ($lead->people === null) {
            return Lead::query()->whereRaw('1 = 0');
        }

        return self::leadsForPeople($lead->people)
                        ->where('id', '!=', $lead->getId());
    }

    public static function getPeopleActiveLeads(People $people): Builder
    {
        $activeStatuses = self::mappedStatusNames($people->company, 'active', ['active', 'created']);

        return self::leadsForPeople($people)
                        ->whereHas('status', fn ($query) => $query->whereIn('name', $activeStatuses));
    }

    public static function getPeopleActiveLead(People $people): ?Lead
    {
        /** @psalm-suppress LessSpecificReturnStatement */
        return self::getPeopleActiveLeads($people)
                        ->orderBy('id', 'desc')
                        ->first();
    }

    public static function getPeopleLastLead(People $people): ?Lead
    {
        /** @psalm-suppress LessSpecificReturnStatement */
        return self::leadsForPeople($people)
                    ->orderBy('id', 'desc')
                    ->first();
    }

    /**
     * The lead a conversation with this person is about when nothing names one: the one being
     * worked, else the most recent.
     */
    public static function getPeopleCurrentLead(People $people): ?Lead
    {
        return self::getPeopleActiveLead($people) ?? self::getPeopleLastLead($people);
    }

    /**
     * "Not active", not "terminal": a status in neither list (Reynolds' "Open") satisfies both
     * this and getPeopleNonClosedLeads().
     */
    public static function getPeopleClosedLeads(People $people): Builder
    {
        return self::leadsForPeople($people)
                        ->whereHas('status', fn ($query) => $query->whereNotIn('name', ['active', 'created']))
                        ->orderBy('id', 'desc');
    }

    public static function getPeopleClosedLead(People $people): ?Lead
    {
        /** @psalm-suppress LessSpecificReturnStatement */
        return self::getPeopleClosedLeads($people)->first();
    }

    /**
     * Open by the status row's `is_open`, the authoritative test (Lead::isOpen()), not the name list
     * getPeopleActiveLeads() still uses. A Duplicate is a held submission, never an open lead.
     */
    public static function getPeopleOpenLeads(People $people): Builder
    {
        return self::leadsForPeople($people)
                        ->isOpen($people->company)
                        ->whereDoesntHave('status', fn ($query) => $query->where('name', Lead::DUPLICATE_STATUS_NAME))
                        ->orderBy('id', 'desc');
    }

    /**
     * A Duplicate is a submission held behind the current lead, not a closed opportunity, so it never
     * stands for the person's last lead. A lead with no `closed_at` closed before the column was
     * stamped, longer ago than any window; `updated_at` would let any later edit bring it back.
     */
    public static function getPeopleLatestClosedLeadSince(People $people, Carbon $since): ?Lead
    {
        /** @psalm-suppress LessSpecificReturnStatement */
        return self::leadsForPeople($people)
                        ->hasClosedLeadStatus($people->company)
                        ->whereDoesntHave('status', fn ($query) => $query->where('name', Lead::DUPLICATE_STATUS_NAME))
                        ->where('closed_at', '>=', $since)
                        ->orderBy('closed_at', 'desc')
                        ->orderBy('id', 'desc')
                        ->first();
    }

    /**
     * Submissions held as Duplicate after the given lead, newest first.
     */
    public static function getPeopleDuplicateLeadsAfter(People $people, Lead $lead): Builder
    {
        return self::leadsForPeople($people)
                        ->where('id', '>', $lead->getId())
                        ->whereHas('status', fn ($query) => $query->where('name', Lead::DUPLICATE_STATUS_NAME))
                        ->orderBy('id', 'desc');
    }

    /**
     * The newest active lead the person is a co-buyer on, never one they are the customer of.
     */
    public static function getPeopleParticipantActiveLead(People $people): ?Lead
    {
        /** @psalm-suppress LessSpecificReturnStatement */
        return Lead::fromApp($people->app)
                    ->fromCompany($people->company)
                    ->notDeleted()
                    ->where('people_id', '!=', $people->getId())
                    ->whereHas(
                        'participants',
                        fn ($query) => $query->where('peoples_id', $people->getId())->where('is_deleted', 0)
                    )
                    ->isOpen($people->company)
                    ->orderBy('id', 'desc')
                    ->first();
    }

    /**
     * @todo The default misses terminal names like 'Won', 'Duplicate' and 'Inactive', and they
     * are per-tenant, so widening the list won't fix it — reading `is_open` from
     * leads_status, as Lead::hasOpenLeadStatus() does, will.
     *
     * @return array<int, string>
     */
    public static function closedStatusNames(CompanyInterface $company): array
    {
        return self::mappedStatusNames($company, 'closed', ['closed', 'sold', 'lost']);
    }

    /**
     * Excludes closed names instead of whitelisting active ones, for CRMs whose vocabulary we
     * don't control: Reynolds publishes live prospects as "Open", which the whitelist hides.
     */
    public static function getPeopleNonClosedLeads(People $people): Builder
    {
        $closedStatuses = self::closedStatusNames($people->company);

        return self::leadsForPeople($people)
                        ->whereHas('status', fn ($query) => $query->whereNotIn('name', $closedStatuses))
                        ->orderBy('id', 'desc');
    }

    /**
     * @param array<int, string> $default
     *
     * @return array<int, string>
     */
    private static function mappedStatusNames(CompanyInterface $company, string $key, array $default): array
    {
        $mappingStatus = $company->get(ConfigurationEnum::MAPPING_STATUS_CRM->value);
        $mapped = is_array($mappingStatus) ? ($mappingStatus[$key] ?? null) : null;

        return is_array($mapped) && $mapped !== [] ? $mapped : $default;
    }
}
