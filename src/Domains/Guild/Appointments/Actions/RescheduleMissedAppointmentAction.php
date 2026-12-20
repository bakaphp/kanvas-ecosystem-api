<?php

declare(strict_types=1);

namespace Kanvas\Guild\Appointments\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Kanvas\Event\Appointments\Enums\OutreachEnum;
use Kanvas\Event\Appointments\Support\AppointmentReconciliation;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\CrmLeadSourceSynchronizer;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutOnChannelAction;
use Kanvas\Intelligence\Agents\Actions\Outreach\ResolveLeadChannelPreferencesAction;
use Kanvas\Intelligence\Agents\Exceptions\AgentMessageNotSentException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Throwable;

/**
 * A day after the company heard of the missed appointment, the agent asks the customer for a new day,
 * once, unless someone already did something about it. The lead is pulled from its CRM first: a
 * rebooking or a close made there is what most often makes the message unnecessary.
 */
class RescheduleMissedAppointmentAction
{
    /**
     * A lead whose CRM stays unreadable this long past the notification is given up on: an unverified
     * lead is the one the message must not go to.
     */
    private const int GIVE_UP_AFTER_HOURS = 48;

    public function __construct(
        protected Event $appointment,
        protected Lead|People|null $attendee,
        protected ?CrmLeadSourceSynchronizer $synchronizer = new CrmLeadSourceSynchronizer(),
    ) {
    }

    /**
     * The agent writes on a lead: its channels, its owner, its open/closed state. An appointment made
     * with a person is written about through their most recent open lead, and not at all without one.
     */
    public static function leadFor(Lead|People $attendee): ?Lead
    {
        return $attendee instanceof Lead
            ? $attendee
            : $attendee->leads()->isOpen($attendee->company)->first();
    }

    /**
     * @return OutreachEnum|null null when the CRM could not be read and the next run should try again
     */
    public function execute(): ?OutreachEnum
    {
        if ($this->attendee === null || (int) $this->attendee->is_deleted === 1) {
            return $this->skip('lead_gone');
        }

        $lead = self::leadFor($this->attendee);

        if ($lead === null) {
            return $this->skip('no_open_lead');
        }

        if (($reason = $this->reasonNotToWrite($lead)) !== null) {
            return $this->skip($reason);
        }

        $missedAt = $this->state()->decidedFor() ?? $this->appointment->startsAt();

        if ($this->synchronizer?->canSync($lead)) {
            try {
                $this->synchronizer->sync($lead);
                $lead->refresh();
            } catch (Throwable $e) {
                Log::warning('Missed appointment reschedule: CRM pull failed', [
                    'event_id' => $this->appointment->getId(),
                    'error' => $e->getMessage(),
                ]);

                return $this->state()->ownerNotifiedAt()->addHours(self::GIVE_UP_AFTER_HOURS)->isPast()
                    ? $this->skip('crm_sync_failed')
                    : null;
            }

            if (($reason = $this->reasonNotToWrite($lead)) !== null) {
                return $this->skip($reason);
            }
        }

        if ($this->wasRebooked($lead, $missedAt)) {
            return $this->skip('rescheduled');
        }

        if ($this->someoneWroteSince($lead)) {
            return $this->skip('someone_followed_up');
        }

        $channels = new ResolveLeadChannelPreferencesAction($lead)->execute();

        if ($channels === []) {
            return $this->skip('no_channel');
        }

        $agent = Agent::forNewLeads($lead->app, $lead->company);

        if ($agent === null) {
            return $this->skip('no_agent');
        }

        return $this->send($lead, $agent, $channels);
    }

    private function reasonNotToWrite(Lead $lead): ?string
    {
        return match (true) {
            ! $lead->isOpen() => 'lead_closed',
            ConsentGuard::isDoNotContact($lead->people, $lead) => 'do_not_contact',
            $lead->isAiMuted() => 'ai_off',
            default => null,
        };
    }

    private function wasRebooked(Lead $lead, ?Carbon $missedAt): bool
    {
        // The CRM pull moves a rebooked appointment by updating this same Event.
        if ($missedAt !== null && $this->appointment->startsAt()?->gt($missedAt)) {
            return true;
        }

        return $lead->events()
            ->whereKeyNot($this->appointment->getId())
            ->whereDoesntHave(
                'eventStatus',
                fn ($status) => $status->whereIn('name', [
                    EventStatusEnum::CANCELLED->value,
                    EventStatusEnum::MISSED->value,
                ])
            )
            ->whereHas('versions', fn ($version) => $version->where('start_at', '>', $missedAt))
            ->exists();
    }

    /**
     * The customer writing in, a salesperson's message or a staff note: anything but the agent's own.
     */
    private function someoneWroteSince(Lead $lead): bool
    {
        $entities = array_filter([$lead, $lead->people]);

        foreach ($entities as $entity) {
            $rows = AppModuleMessage::query()
                ->forEntity($entity)
                ->where('apps_id', $lead->apps_id)
                ->where('created_at', '>', $this->state()->ownerNotifiedAt())
                ->with('message')
                ->get();

            foreach ($rows as $row) {
                $message = $row->message;

                if ($message !== null
                    && (int) $message->is_deleted !== 1
                    && ! (bool) ($message->getMessage()['from_ia'] ?? false)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array{channel_type: string, recipient: string}> $channels
     */
    protected function send(Lead $lead, Agent $agent, array $channels): OutreachEnum
    {
        $errors = [];

        foreach ($channels as $pair) {
            $reachOut = $this->reachOut($lead, $agent, $pair);

            try {
                $reachOut->execute();
            } catch (AgentMessageNotSentException $e) {
                if ($e->decision !== null) {
                    return $this->skip('agent_declined: ' . $e->decision->reason);
                }

                $errors[] = $pair['channel_type'] . ': ' . $e->getMessage();

                continue;
            } catch (Throwable $e) {
                report($e);
                $errors[] = $pair['channel_type'] . ': ' . $e->getMessage();

                continue;
            }

            // A message the provider refused (no number connected, a carrier error) reached nobody.
            if (($refusal = $reachOut->refusal()) !== null) {
                $errors[] = $pair['channel_type'] . ': ' . $refusal;

                continue;
            }

            // Outside the try: a failed write here must not read as a failed send and try the next channel.
            $this->state()->recordOutreach(OutreachEnum::SENT, $pair['channel_type']);

            return OutreachEnum::SENT;
        }

        return $this->skip('send_failed: ' . implode('; ', $errors));
    }

    /**
     * @param array{channel_type: string, recipient: string} $pair
     */
    protected function reachOut(Lead $lead, Agent $agent, array $pair): AgentReachOutOnChannelAction
    {
        return new AgentReachOutOnChannelAction(
            lead: $lead,
            agent: $agent,
            channelType: $pair['channel_type'],
            recipient: $pair['recipient'],
            deferDelivery: $lead->isAiSupport(),
            instruction: $this->instruction($pair['channel_type']),
            tags: ['agent-reach-out', 'missed-appointment'],
        );
    }

    private function instruction(string $channelType): string
    {
        return sprintf(
            'The customer had an appointment on %s and did not come in, and nobody has followed up since. '
            . 'Send them one short, friendly %s message asking when would be a good day to reschedule, in the '
            . 'language they use with us. For example: "Sorry we missed you yesterday! Just checking in to see '
            . 'when would be a good day for you to reschedule." Say when it was the way that fits today\'s date. '
            . 'Use get_lead_ref to load context. If they answer with a day, book it with your appointment tool.',
            NotifyMissedAppointmentAction::localStartTime($this->appointment),
            $channelType,
        );
    }

    private function skip(string $reason): OutreachEnum
    {
        $this->state()->recordOutreach(OutreachEnum::SKIPPED, $reason);

        return OutreachEnum::SKIPPED;
    }

    private function state(): AppointmentReconciliation
    {
        return AppointmentReconciliation::of($this->appointment);
    }
}
