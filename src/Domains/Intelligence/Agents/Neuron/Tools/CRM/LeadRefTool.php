<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Carbon\Carbon;
use Kanvas\Connectors\SalesAssist\Actions\AssignDealerTagToLeadAction;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Event\Events\Services\ResourceAppointmentService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadLinkService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Lead Reference', category: 'crm')]
class LeadRefTool extends Tool
{
    use LinksRecordsToAdmin;
    use ResolvesLeadForTool;

    protected string $name = 'get_lead_ref';

    protected ?string $description = 'Get the full reference data of the lead including personal info (age), owner, tags,
        lot (the dealership location the lead is assigned to, null when the company has one location or none is assigned yet),
        vehicle of interest, trade-in vehicle, company, contacts (emails, phones), address, photo, and whether this is a new or a
        returning customer (use get_past_opportunities for the details of a returning one).
        `links`, present only when the company configured its own lead links, holds each one by name already filled
        in for this lead and shortened.
        `owner.phone`, present only when the company lets its agents give it out, is the direct number of the
        person the lead is assigned to.
        `leads_attempts`, present only when the lead has any, lists the payloads the lead arrived with,
        oldest first: where each came from and what was sent (the comments the customer wrote, the vehicle
        and price they asked about, the provider).
        Call this once at the start of the conversation to know who you are talking to. Do not call it again.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The ID of the lead provided in the conversation context.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $lead_id): array
    {
        $result = $this->resolveLeadInReadScopeOrError($lead_id);
        if (is_array($result)) {
            return $result;
        }
        $lead = $result;
        /** @var \Kanvas\Companies\Models\Companies|null $company */
        $company = $lead->company;
        $people = $lead->people;

        return [
            'lead_id' => $lead->id,
            'lead_uuid' => $lead->uuid,
            'admin_url' => $this->adminUrlOf($lead),
            'title' => $lead->title,
            'description' => $lead->description,
            'created_at' => $lead->created_at?->toIso8601String(),
            'status' => $lead->status()->first()?->name,
            'source' => $lead->source()->first()?->name,
            'type' => $lead->type()->first()?->name,
            'pipeline' => $lead->pipeline()->first()?->name,
            'stage' => $lead->stage()->first()?->name,
            'is_handed_off' => (bool) ($lead->get(ConfigurationEnum::AGENT_HAND_OFF->value) ?? false),
            'owner' => $lead->owner ? [
                'id' => $lead->owner->id,
                'name' => trim($lead->owner->firstname . ' ' . $lead->owner->lastname),
                'email' => $lead->owner->email,
                ...array_filter(['calendar_link' => LeadLinkService::ownerCalendarLink($lead)]),
                ...array_filter(['phone' => $this->ownerPhoneOf($lead)]),
            ] : null,
            'vehicle_interest' => $lead->get(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value),
            'vehicle_trade_in' => $lead->get(LeadCustomFieldEnum::TRADE_IN->value),
            'tags' => $lead->tags()->pluck('name')->all(),
            'lot' => AssignDealerTagToLeadAction::lotOf($lead),
            'people' => $people ? [
                'id' => $people->id,
                'name' => $people->getName(),
                'firstname' => $people->firstname,
                'middlename' => $people->middlename,
                'lastname' => $people->lastname,
                'dob' => $people->dob?->format('Y-m-d'),
                'age' => $people->dob?->age,
                'photo' => $people->getPhoto()?->url,

                'contacts' => $people->contacts()->with('type')->get()->map(fn ($contact) => [
                    'type' => $contact->type?->name,
                    'value' => $contact->value,
                    'is_opt_out' => (bool) $contact->is_opt_out,
                ])->toArray(),

                'addresses' => $people->address()->get()->map(fn ($address) => [
                    'address' => $address->address,
                    'address_2' => $address->address_2,
                    'city' => $address->city,
                    'state' => $address->state,
                    'country' => $address->country?->name,
                    'zip' => $address->zip,
                    'is_default' => (bool) $address->is_default,
                ])->toArray(),
            ] : null,

            'company' => $company ? [
                'id' => $company->id,
                'uuid' => $company->uuid,
                'name' => $company->name,
                'email' => $company->email,
                'phone' => $company->phone,
                'website' => $company->website,
                'address' => $company->address,
                'address_2' => $company->address_2,
                'city' => $company->city,
                'state' => $company->state,
                'country' => $company->country,
                'zip' => $company->zip,
                'zipcode' => $company->zipcode,
                'country_code' => $company->country_code,
                'timezone' => $company->timezone,
                'language' => $company->language,
                'is_active' => (bool) $company->is_active,
                'photo' => $company->getPhoto()?->url,
            ] : null,

            'appointments' => $this->buildAppointmentsList($lead),
            ...$this->buildCustomerType($lead),
            ...array_filter(['links' => LeadLinkService::linksFor($lead)]),
            ...array_filter(['leads_attempts' => $this->buildLeadsAttempts($lead)]),
        ];
    }

    /**
     * Every payload the lead arrived with, oldest first. An ADF attempt gives its parsed form when the
     * CRM gave one: the XML says the same and costs more to read.
     *
     * @return list<array<string, mixed>>
     */
    private function buildLeadsAttempts(Lead $lead): array
    {
        return $lead->attempts()
            ->orderBy('id')
            ->get()
            ->map(fn (LeadAttempt $attempt): array => [
                'source' => $attempt->source,
                'format' => $attempt->format?->value,
                'created_at' => (string) $attempt->created_at,
                'request' => $this->requestOf($attempt),
            ])
            ->all();
    }

    private function requestOf(LeadAttempt $attempt): mixed
    {
        $request = $attempt->request;

        if (! is_array($request)) {
            return $request;
        }

        if ($attempt->format === LeadAttemptFormatEnum::ADF) {
            return ($request['parsed'] ?? null) ?: ($request['raw'] ?? null);
        }

        // The receiver's key came in with the posted body and is no part of what the customer sent.
        unset($request['public_key']);

        return $request;
    }

    /**
     * Count only — the history itself is get_past_opportunities, so this reference payload stays small.
     *
     * @return array{customer_type: string, past_opportunities_count: int}
     */
    private function buildCustomerType(Lead $lead): array
    {
        $count = LeadsRepository::getPastOpportunities($lead)->count();

        return [
            'customer_type' => $count === 0 ? 'new' : 'returning',
            'past_opportunities_count' => $count,
        ];
    }

    /**
     * A rep's number reaches the customer only when the company opted in. The office line goes first:
     * the cell is often a personal one, kept on the user for their own notifications.
     */
    private function ownerPhoneOf(Lead $lead): ?string
    {
        if (! $lead->company?->getBool(LeadConfigurationEnum::AGENT_SHARES_OWNER_PHONE->value)) {
            return null;
        }

        return Str::trimToNull($lead->owner?->phone_number) ?? Str::trimToNull($lead->owner?->cell_phone_number);
    }

    /**
     * Split the lead's events into upcoming vs past so the agent doesn't
     * confuse a 6-week-old completed demo with a still-pending one. Status
     * (scheduled / completed / cancelled / …) comes from event_status and
     * is surfaced so the LLM can reason about state without inferring from
     * the date alone.
     *
     * @return array{upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>}
     */
    private function buildAppointmentsList(Lead $lead): array
    {
        $tz = $lead->company?->timezone ?? 'UTC';
        $now = Carbon::now($tz);

        $upcoming = [];
        $past = [];

        foreach (ResourceAppointmentService::for($lead) as $event) {
            $date = $event->versions->first()?->dates->first();

            $row = [
                'event_id' => $event->getId(),
                'uuid' => $event->uuid,
                'name' => $event->name,
                'description' => $event->description,
                'meeting_link' => $event->meeting_link,
                'date' => $date?->event_date?->format('Y-m-d'),
                'start_time' => $date?->start_time,
                'end_time' => $date?->end_time,
                'status' => $event->eventStatus?->name,
                'event_status_id' => $event->event_status_id,
            ];

            // No schedule attached — treated as past so the LLM doesn't surface it as live.
            if (ResourceAppointmentService::startsAt($event, $tz)?->greaterThanOrEqualTo($now) === true) {
                $upcoming[] = $row;
            } else {
                $past[] = $row;
            }
        }

        // Order upcoming soonest-first; past most-recent-first.
        usort($upcoming, fn (array $a, array $b): int => strcmp(
            (string) ($a['date'] . ' ' . $a['start_time']),
            (string) ($b['date'] . ' ' . $b['start_time']),
        ));

        return [
            'upcoming' => $upcoming,
            'past' => array_slice($past, 0, 5),
        ];
    }
}
