<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Baka\Validations\EmailDomain;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingTargetTypeEnum;

/**
 * Deterministic CRM match for a meeting's outside attendees, no LLM: each attendee's open deals and
 * open leads, and for an attendee with neither, their organization (the one they are linked to, else
 * the one their email domain belongs to). A closed deal or lead is never a target. A lead that already
 * became a matched deal is dropped, and so is an organization that owns a matched deal or lead, so an
 * opportunity isn't competing with its own earlier stage or its own account. Deals come first, then
 * leads, most recently updated first: that order is the tie-break when the classifier can't choose.
 */
class MatchSignalToRecordsAction
{
    private const int MAX_DEALS = 5;
    private const int MAX_LEADS = 5;
    private const int MAX_ORGANIZATIONS = 5;

    /**
     * @param list<string> $externalEmails
     * @param list<RoutingTargetTypeEnum> $types the levels this receiver routes to
     */
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly array $externalEmails,
        private readonly array $types,
    ) {
    }

    /**
     * @return list<RoutingCandidate>
     */
    public function execute(): array
    {
        if ($this->externalEmails === []) {
            return [];
        }

        /** @var Collection<int, People> $people */
        $people = PeoplesRepository::getByAnyContact($this->app, $this->company, $this->externalEmails)
            ->with(['contacts', 'organizations'])
            ->get();

        $deals = in_array(RoutingTargetTypeEnum::DEAL, $this->types, true) ? $this->openDeals($people) : [];
        $leads = in_array(RoutingTargetTypeEnum::LEAD, $this->types, true) ? $this->openLeads($people, $deals) : [];

        $organizations = in_array(RoutingTargetTypeEnum::ORGANIZATION, $this->types, true)
            ? $this->organizations($people, [...$deals, ...$leads])
            : [];

        return [
            ...array_map(RoutingCandidate::forDeal(...), $deals),
            ...array_map(RoutingCandidate::forLead(...), $leads),
            ...array_map(RoutingCandidate::forOrganization(...), $organizations),
        ];
    }

    /**
     * @param Collection<int, People> $people
     *
     * @return list<Deal>
     */
    private function openDeals(Collection $people): array
    {
        if ($people->isEmpty()) {
            return [];
        }

        return Deal::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->whereIn('people_id', $people->pluck('id')->all())
            ->hasOpenDealStatus($this->company)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::MAX_DEALS)
            ->get()
            ->all();
    }

    /**
     * @param Collection<int, People> $people
     * @param list<Deal> $deals
     *
     * @return list<Lead>
     */
    private function openLeads(Collection $people, array $deals): array
    {
        if ($people->isEmpty()) {
            return [];
        }

        $convertedLeadIds = array_values(array_filter(array_map(
            static fn (Deal $deal): int => (int) $deal->leads_id,
            $deals
        )));

        return Lead::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->whereIn('people_id', $people->pluck('id')->all())
            ->whereNotIn('id', $convertedLeadIds)
            ->hasOpenLeadStatus($this->company)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::MAX_LEADS)
            ->get()
            ->all();
    }

    /**
     * @param Collection<int, People> $people
     * @param list<Deal|Lead> $opportunities the deals and leads already matched
     *
     * @return list<Organization>
     */
    private function organizations(Collection $people, array $opportunities): array
    {
        $peopleWithOpportunity = array_flip(array_map(
            static fn (Deal|Lead $opportunity): int => (int) $opportunity->people_id,
            $opportunities
        ));
        $emailsWithOpportunity = [];
        $found = [];

        foreach ($people as $person) {
            if (isset($peopleWithOpportunity[$person->getId()])) {
                foreach ($this->emailsOf($person) as $email) {
                    $emailsWithOpportunity[$email] = true;
                }

                continue;
            }

            foreach ($person->organizations as $organization) {
                $found[$organization->getId()] = $organization;
            }
        }

        // One lookup per domain: several attendees from the same company are the usual case.
        $emailByDomain = [];
        foreach ($this->externalEmails as $email) {
            $domain = EmailDomain::companyDomain($email);
            if ($domain !== null && ! isset($emailsWithOpportunity[$email])) {
                $emailByDomain[$domain] ??= $email;
            }
        }

        foreach ($emailByDomain as $email) {
            foreach (Organization::findByEmailDomain($this->app, $this->company, $email) as $organization) {
                $found[$organization->getId()] = $organization;
            }
        }

        $ownedByOpportunity = array_flip(array_map(
            static fn (Deal|Lead $opportunity): int => (int) $opportunity->organization_id,
            $opportunities
        ));

        // The pivot is a raw FK that imports and merges write, so a linked organization is checked
        // against the tenant here rather than trusted.
        $organizations = array_filter(
            $found,
            fn (Organization $organization): bool => ! isset($ownedByOpportunity[$organization->getId()])
                && (int) $organization->companies_id === $this->company->getId()
                && (int) $organization->apps_id === $this->app->getId()
                && ! $organization->is_deleted
        );

        return array_slice(array_values($organizations), 0, self::MAX_ORGANIZATIONS);
    }

    /**
     * @return list<string>
     */
    private function emailsOf(People $person): array
    {
        return $person->contacts
            ->filter(static fn (Contact $contact): bool => Contact::isEmailType((int) $contact->contacts_types_id))
            ->map(static fn (Contact $contact): string => strtolower(trim((string) $contact->value)))
            ->values()
            ->all();
    }
}
