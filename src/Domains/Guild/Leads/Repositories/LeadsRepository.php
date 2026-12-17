<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Repositories;

use Baka\Contracts\CompanyInterface;
use Baka\Enums\StateEnums;
use Baka\Traits\SearchableTrait;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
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

    /**
     * Every lead the person owns, Duplicate ones too: what was said on a lead stays part of the
     * person's history after the lead is marked a duplicate.
     */
    public static function getPeopleLeadsWithHistory(People $people): Builder
    {
        return self::leadsForPeople($people);
    }

    /**
     * The person's own leads that count for their AI settings: a co-buyer's seat on someone else's
     * lead does not, and neither does a deleted or Duplicate lead.
     */
    public static function getPeopleOwnLeads(People $people): Builder
    {
        return self::leadsForPeople($people)
                    ->whereDoesntHave('status', fn ($status) => $status->where('name', 'Duplicate'));
    }

    public static function getPeopleOpenLeads(People $people): Builder
    {
        return self::getPeopleOwnLeads($people)->hasOpenLeadStatus($people->company);
    }

    public static function getPeopleNewestOpenLead(People $people): ?Lead
    {
        return self::getPeopleOpenLeads($people)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->first();
    }

    /**
     * The lead a person's AI settings follow (PeopleAiState): kept while it is open, so not always
     * the newest one. Not getPeopleCurrentLead(), which guesses for a conversation that names no lead.
     */
    public static function getPeopleAiStateLead(People $people, PeopleAiState $state): ?Lead
    {
        return $state->currentLeadId === null
            ? null
            : self::getPeopleOwnLeads($people)->find($state->currentLeadId);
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
