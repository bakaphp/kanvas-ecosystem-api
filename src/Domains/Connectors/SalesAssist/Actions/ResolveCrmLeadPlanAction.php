<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Actions;

use Baka\Support\Str;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\SalesAssist\Contracts\CrmLeadDriver;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadPlan;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\Enums\CrmLeadSyncOutcomeEnum;
use Kanvas\Connectors\SalesAssist\Exceptions\CrmLeadSyncException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;

/**
 * Decides what a sync will do. Reads only: nothing is written until the plan has been checked.
 */
class ResolveCrmLeadPlanAction
{
    /** shortcut: one fixed age for every company; make it a company setting if a dealer needs another. */
    private const int OLD_CLOSED_LEAD_DAYS = 30;

    /**
     * shortcut: fixed; wide enough for a migrated deal (an eLeads lead seen 18h after its Focus
     * prospect). Make it a company setting if a migration's dates drift further.
     */
    private const int ADOPTION_WINDOW_DAYS = 7;

    private ?bool $closedInCrm = null;

    public function __construct(
        protected readonly CrmLeadSync $data,
        protected readonly CrmLeadDriver $driver
    ) {
    }

    public function execute(): CrmLeadPlan
    {
        $lead = $this->leadByCrmId();

        if ($lead instanceof Lead) {
            $people = $lead->people;
            $this->assertSameCustomer($people);

            return new CrmLeadPlan(CrmLeadSyncOutcomeEnum::OPENED, $people, $lead);
        }

        $match = new FindCrmPeopleAction($this->data, $this->driver)->execute();

        if ($match === null && ! $this->driver->canCreate()) {
            throw CrmLeadSyncException::notFound();
        }

        if ($match === null) {
            return new CrmLeadPlan(
                $this->withoutLeadId() || $this->isOldClosedLead()
                    ? CrmLeadSyncOutcomeEnum::PEOPLE_ONLY
                    : CrmLeadSyncOutcomeEnum::CREATED_ALL
            );
        }

        $lead = $this->activeLead($match->people);

        if (! $lead instanceof Lead) {
            return new CrmLeadPlan(
                outcome: $this->withoutLeadId() || ! $this->driver->canCreate() || $this->isOldClosedLead()
                    ? CrmLeadSyncOutcomeEnum::PEOPLE_ONLY
                    : CrmLeadSyncOutcomeEnum::CREATED_LEAD,
                people: $match->people,
                ambiguous: $match->ambiguous
            );
        }

        $outcome = $this->withoutLeadId()
            ? CrmLeadSyncOutcomeEnum::OPENED
            : CrmLeadSyncOutcomeEnum::ADOPTED;

        return new CrmLeadPlan(
            outcome: $outcome,
            people: $match->people,
            lead: $lead,
            ambiguous: $match->ambiguous
        );
    }

    /**
     * A lead is never created without the CRM's id for it: with no id the call opens a lead that
     * already exists, and otherwise only the people is made. A CRM that cannot create stops at what
     * it finds the same way.
     */
    private function withoutLeadId(): bool
    {
        return $this->data->identity->lead_id === null;
    }

    /**
     * A deal the CRM closed and opened long ago is history, not work: creating it now would show it as
     * a lead dated today. A dealer migrated from another CRM has years of these on every customer.
     */
    private function isOldClosedLead(): bool
    {
        $createdAt = $this->crmCreatedAt();

        return $createdAt !== null
            && $this->isClosedInCrm()
            && $createdAt->lt(now()->subDays(self::OLD_CLOSED_LEAD_DAYS));
    }

    private function isClosedInCrm(): bool
    {
        if ($this->closedInCrm !== null) {
            return $this->closedInCrm;
        }

        $status = $this->driver->resolveStatusName(Str::trimToNull($this->data->lead?->status));
        $closed = array_map('strtolower', LeadsRepository::closedStatusNames($this->data->company));

        return $this->closedInCrm = $status !== null && in_array(strtolower($status), $closed, true);
    }

    /**
     * Without the CRM's date, any unlinked lead may be adopted, as before. With it, only by the CRM lead
     * created near it: a customer who comes back gets a new CRM lead, which must not take over the old
     * deal. And never by a closed one, which would close a lead that may hold a live conversation.
     */
    private function mayAdopt(Lead $lead, ?Carbon $crmCreatedAt): bool
    {
        return $crmCreatedAt === null
            || (! $this->isClosedInCrm()
                && abs($lead->created_at->diffInDays($crmCreatedAt)) <= self::ADOPTION_WINDOW_DAYS);
    }

    /**
     * Null when the CRM sent no date or one that does not parse: adopting and creating then work as
     * before, which is what eLead and an older extension build get. Focus sends UTC without the offset.
     */
    private function crmCreatedAt(): ?Carbon
    {
        $value = Str::trimToNull($this->data->lead?->created_at);

        if ($value === null) {
            return null;
        }

        try {
            return Carbon::parse($value, 'UTC');
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function leadByCrmId(): ?Lead
    {
        $leadId = $this->data->identity->lead_id;

        if ($leadId === null) {
            return null;
        }

        /** @var Lead|null $lead */
        $lead = Lead::getByCustomFieldBuilderTransactionSafe($this->driver->leadIdField(), $leadId, $this->data->company)
            ->fromApp($this->data->app)
            ->fromCompany($this->data->company)
            ->notDeleted()
            ->orderBy('id')
            ->first();

        return $lead;
    }

    /**
     * The lead the CRM's id names belongs to a customer who already carries another id of this CRM:
     * the ids contradict each other and nothing is guessed.
     */
    private function assertSameCustomer(?People $people): void
    {
        $field = $this->driver->clientIdField();

        if ($field === null || ! $people instanceof People) {
            return;
        }

        $stored = Str::trimToNull((string) $people->get($field));

        if ($stored !== null && $stored !== $this->data->identity->client_id) {
            throw CrmLeadSyncException::clientLeadMismatch();
        }
    }

    /**
     * The most recently updated active lead of the people, "active" being the company's own
     * `mapping_status_crm` list. With a CRM lead id in hand, a lead that already carries a different one
     * is another CRM lead and is skipped; without one there is nothing to contradict.
     */
    private function activeLead(People $people): ?Lead
    {
        $incoming = $this->data->identity->lead_id;
        $crmCreatedAt = $incoming === null ? null : $this->crmCreatedAt();

        $leads = LeadsRepository::getPeopleActiveLeads($people)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        foreach ($leads as $lead) {
            if ($incoming === null) {
                return $lead;
            }

            $stored = Str::trimToNull((string) $lead->get($this->driver->leadIdField()));

            if ($stored === $incoming || ($stored === null && $this->mayAdopt($lead, $crmCreatedAt))) {
                return $lead;
            }
        }

        return null;
    }
}
