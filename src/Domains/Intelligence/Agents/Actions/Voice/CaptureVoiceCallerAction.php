<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Voice;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Actions\UpdatePeopleProfileAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\CreateLeadAction;
use Kanvas\Guild\Leads\Actions\CreateLeadReceiverAction;
use Kanvas\Guild\Leads\DataTransferObject\Lead as LeadData;
use Kanvas\Guild\Leads\DataTransferObject\LeadReceiver;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\LeadSources\Actions\CreateLeadSourceAction;
use Kanvas\Guild\LeadSources\DataTransferObject\LeadSource;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Intelligence\Leads\Services\ContactHistoryService;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;
use Throwable;

use function Sentry\captureException;

/**
 * Voice data plane: capture the caller the agent is talking to.
 *
 * The first call records a People and no lead, so the caller is recognized next time; a lead is
 * opened once they qualify (qualifiesForLead()). The person is the record of every call, lead or
 * not: the call summary is appended to the person's contact history, which the next call and the
 * lead's SMS agent session read back (ContactHistoryService::forLead() merges in the person's).
 * A staff member calling in (VoiceCallerLookupService::staffCaller()) is a colleague, not a
 * customer: nothing is captured for them, and no contact or lead is created from their number.
 * Best-effort: returns a result the LLM can speak; never throws.
 */
class CaptureVoiceCallerAction
{
    private readonly ?string $name;
    private readonly ?string $interest;
    private readonly ?string $summary;
    private readonly ?string $appointmentPreference;

    public function __construct(
        private readonly Agent $agent,
        private readonly string $phone,
        ?string $name = null,
        ?string $interest = null,
        private readonly bool $interested = false,
        private readonly ?string $direction = null,
        ?string $summary = null,
        private readonly bool $wantsAppointment = false,
        ?string $appointmentPreference = null,
        private readonly ?int $peopleId = null,
    ) {
        $this->name = Str::trimToNull($name);
        $this->interest = Str::trimToNull($interest);
        $this->summary = Str::trimToNull($summary);
        $this->appointmentPreference = Str::trimToNull($appointmentPreference);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        try {
            return $this->capture();
        } catch (Throwable $e) {
            captureException($e);
            // The spoken message is deliberately generic, so the reason is logged here.
            logger()->error('captureVoiceLead failed', [
                'phone' => $this->phone,
                'agent_id' => $this->agent->getId(),
                'direction' => $this->direction,
                'exception' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return ['status' => 'error', 'message' => "I couldn't save the caller details just now."];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function capture(): array
    {
        $company = $this->agent->company;
        if ($company === null) {
            return ['status' => 'error', 'message' => 'No company is set for this agent.'];
        }

        if (VoiceCallerLookupService::staffCaller($this->agent, $this->direction, $this->phone) !== null) {
            return [
                'status' => 'skipped',
                'reason' => 'staff_caller',
                'message' => 'A staff member is calling, so nothing was saved as a contact or lead.',
            ];
        }

        $user = $company->getAiAgentUser() ?? $this->agent->user;
        $existing = VoiceCallerLookupService::resolve(
            $this->agent->app,
            $company,
            $this->phone,
            $this->peopleId
        );
        $people = $existing ?? new CreateVoiceCallerPeopleAction($this->agent, $this->phone, $user)->execute();
        $this->saveCallerDetails($people);

        $lead = LeadsRepository::getPeopleActiveLead($people);
        $createdLead = $lead === null && $this->qualifiesForLead(isReturning: $existing !== null);
        if ($createdLead) {
            $lead = $this->createLeadFromPeople($people, $user);
        }

        // Only a summary marks the end of a conversation; interest-only mid-call
        // captures would otherwise add several entries for one call. Always on the person:
        // a contact who never becomes a lead keeps a full history, and one who does keeps
        // everything from before and after the promotion in one place.
        if ($this->summary !== null) {
            new ContactHistoryService()->record(
                entity: $people,
                channel: 'voice',
                direction: $this->direction,
                summary: $this->buildContextInfo(),
                agentId: $this->agent->getId(),
            );
        }

        return [
            'status' => 'success',
            'people_id' => $people->getId(),
            'lead_id' => $lead?->getId(),
            'created_lead' => $createdLead,
            'is_returning' => $existing !== null,
            'message' => $createdLead
                ? 'Saved the caller and created a lead.'
                : 'Saved the caller details.',
        ];
    }

    /**
     * Placing an outbound call is not itself a signal, so it needs clear intent; an inbound caller
     * also qualifies by calling a second time. Asking for an appointment is intent, whatever the
     * model set `interested` to.
     */
    private function qualifiesForLead(bool $isReturning): bool
    {
        $intent = $this->interested || $this->wantsAppointment;

        return $this->direction === 'outbound' ? $intent : ($isReturning || $intent);
    }

    private function saveCallerDetails(People $people): void
    {
        if ($this->name !== null) {
            $this->applyName($people);
        }
        if ($this->interest !== null) {
            $people->set('voice_interest', $this->interest);
        }
        if (! $this->wantsAppointment) {
            return;
        }

        $people->set('voice_wants_appointment', '1');
        if ($this->appointmentPreference !== null) {
            $people->set('voice_appointment_preference', $this->appointmentPreference);
        }
    }

    /**
     * Fills in the placeholder only: a name already on the contact is never overwritten. The
     * profile action keeps `name`, which lists and lead titles show, in step with the parts.
     */
    private function applyName(People $people): void
    {
        if (! VoiceCallerLookupService::isPlaceholderName($people->getName())) {
            return;
        }

        $parts = preg_split('/\s+/', $this->name, 2) ?: [];
        new UpdatePeopleProfileAction(
            people: $people,
            app: $this->agent->app,
            firstname: $parts[0] ?? '',
            lastname: $parts[1] ?? '',
        )->execute();
    }

    private function createLeadFromPeople(People $people, Users $user): Lead
    {
        // "Warm" is a seeded default that older companies can lack; capture must not fail on it.
        $leadType = LeadType::firstOrCreate(
            [
                'apps_id' => $people->app->getId(),
                'companies_id' => $people->company->getId(),
                'name' => 'Warm',
            ],
            [
                'description' => 'Warm',
                'is_active' => 1,
            ],
        );

        $leadSource = new CreateLeadSourceAction(
            new LeadSource(
                app: $people->app,
                company: $people->company,
                leads_types_id: $leadType->getId(),
                name: 'voice',
                is_active: true,
                description: 'voice',
            )
        )->execute();

        $leadReceiver = new CreateLeadReceiverAction(
            new LeadReceiver(
                app: $people->app,
                branch: $people->company->defaultBranch,
                user: $user,
                agent: $user,
                name: 'Voice Agent',
                source: 'Voice Agent',
                isDefault: false,
                lead_sources_id: $leadSource->getId(),
                lead_types_id: $leadType->getId(),
            )
        )->execute();

        $leadData = new LeadData(
            app: $people->app,
            branch: $people->company->defaultBranch,
            user: $user,
            title: $this->leadTitle($people),
            pipeline_stage_id: 0,
            people: new PeopleDto(
                app: $people->app,
                branch: $people->company->defaultBranch,
                user: $user,
                firstname: (string) $people->firstname,
                contacts: Contact::collect($people->contacts()->get()->toArray(), DataCollection::class),
                address: Address::collect([], DataCollection::class),
                lastname: (string) $people->lastname,
                id: $people->id,
            ),
            leads_owner_id: 0,
            status_id: 0,
            type_id: $leadType->getId(),
            source_id: $leadSource->getId(),
            receiver_id: $leadReceiver->getId(),
            description: $this->leadDescription(),
        );

        $lead = new CreateLeadAction($leadData)->execute();
        $lead->addTags(['voice-agent']);

        return $lead;
    }

    /**
     * Who, how they came in and what they want, e.g.
     * "Rafael Lopez — Outbound voice call — interested in a 2024 Camry".
     */
    private function leadTitle(People $people): string
    {
        $who = VoiceCallerLookupService::isPlaceholderName($people->name)
            ? $this->phone
            : trim((string) $people->name);

        return implode(' — ', array_filter([
            $who,
            "{$this->directionLabel()} voice call",
            $this->interest,
        ]));
    }

    private function leadDescription(): string
    {
        return implode(' ', array_filter([
            "{$this->directionLabel()} voice call captured by the AI agent.",
            $this->interestNote(),
            $this->summary,
            $this->appointmentNote(),
        ]));
    }

    /**
     * What the next agent should know about this call, one item per line.
     */
    private function buildContextInfo(): string
    {
        // Summary first: it carries the runtime's "[voice <direction> <date>, <outcome>]"
        // header, which ContactHistoryService keeps as the line's header.
        return implode("\n", array_filter([
            $this->summary,
            $this->interestNote(),
            $this->appointmentNote(),
        ]));
    }

    private function directionLabel(): string
    {
        return $this->direction === 'outbound' ? 'Outbound' : 'Inbound';
    }

    private function interestNote(): ?string
    {
        return $this->interest !== null ? "Interest: {$this->interest}" : null;
    }

    private function appointmentNote(): ?string
    {
        if (! $this->wantsAppointment) {
            return null;
        }

        return $this->appointmentPreference !== null
            ? "Wants an appointment: {$this->appointmentPreference}."
            : 'Wants an appointment.';
    }
}
