<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\SingleActiveLead\AiSettingsStamp;
use Kanvas\Guild\Leads\SingleActiveLead\CurrentLead;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;
use Kanvas\Guild\Leads\SingleActiveLead\SingleActiveLead;

/**
 * The one answer to "which lead is this person's current one". Sticky: the lead the settings were
 * stamped for stays current while it is open, so a second submission changes nothing. Otherwise
 * the newest open lead, otherwise the latest lead closed within the window, otherwise none.
 */
final class CurrentLeadResolver
{
    public function resolve(People $people): CurrentLead
    {
        $stampedLeadId = AiSettingsStamp::of($people)?->leadId;
        $open = LeadsRepository::getPeopleOpenLeads($people)->get();
        $current = $open->first(fn (Lead $lead): bool => $lead->getId() === $stampedLeadId) ?? $open->first();

        if ($current !== null) {
            return new CurrentLead(
                lead: $current,
                context: LeadContextEnum::OPEN,
                held: $this->held($people, $current, $open),
            );
        }

        $since = Carbon::now()->subDays(SingleActiveLead::CLOSED_LEAD_WINDOW_DAYS);
        $closed = LeadsRepository::getPeopleLatestClosedLeadSince($people, $since);

        if ($closed === null) {
            return new CurrentLead(lead: null, context: LeadContextEnum::NO_LEAD, held: collect());
        }

        return new CurrentLead(
            lead: $closed,
            context: $closed->closeSold() ? LeadContextEnum::CLOSED_SOLD : LeadContextEnum::CLOSED_NOT_SOLD,
            held: $this->held($people, $closed, $open),
        );
    }

    /**
     * Two kinds of waiting lead: another open one (a CRM sent it and has not settled yet) and a
     * submission Kanvas held as Duplicate after the current lead (apps with no CRM).
     *
     * @param Collection<int, Lead> $open
     *
     * @return Collection<int, Lead>
     */
    private function held(People $people, Lead $current, Collection $open): Collection
    {
        return $open
            ->reject(fn (Lead $lead): bool => $lead->is($current))
            ->merge(LeadsRepository::getPeopleDuplicateLeadsAfter($people, $current)->get())
            ->sortByDesc(fn (Lead $lead): int => $lead->getId())
            ->values();
    }
}
