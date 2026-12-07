<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;

/**
 * A lead's opening and closing, written as one message per event into the conversation of every person
 * on the lead. The message names only its lead (its one app_module_message); what the lead is now and what
 * each person is to it is read when a client draws the event, never stored here.
 */
class LeadTimelineService
{
    public static function isEnabledFor(Lead $lead): bool
    {
        return (bool) $lead->company->get(ConfigurationEnum::LEAD_TIMELINE_EVENTS_ENABLED->value, false);
    }

    /**
     * What the lead's own columns can date: it opened when it was created, and it is closed if it is
     * closed now. A lead that was reopened has no record of when.
     *
     * @return list<array{0: LeadTimelineEventEnum, 1: Carbon|null}>
     */
    public function datedEventsOf(Lead $lead): array
    {
        $events = [[LeadTimelineEventEnum::OPENED, $lead->created_at]];

        if ($lead->closed_at !== null) {
            $events[] = [LeadTimelineEventEnum::CLOSED, $lead->closed_at];
        }

        return $events;
    }

    /**
     * The buyer and every co-buyer, once each.
     *
     * @return Collection<int, People>
     */
    public function peopleOf(Lead $lead): Collection
    {
        return collect([$lead->people])
            ->merge($lead->participants()->notDeleted()->with('people')->get()->pluck('people'))
            ->filter()
            ->unique(fn (People $people) => $people->getId())
            ->values();
    }

    /**
     * @return Collection<int, Message>
     */
    public function eventsOf(Lead $lead): Collection
    {
        return Message::query()
            ->fromApp($lead->app)
            ->where('slug', 'like', $this->slugPrefix($lead) . '%')
            ->get();
    }

    /**
     * Opening happens once per lead; closing and reopening can repeat, so they carry the moment they happened.
     */
    public function slugFor(Lead $lead, LeadTimelineEventEnum $event, ?Carbon $at = null): string
    {
        $moment = $event === LeadTimelineEventEnum::OPENED
            ? ''
            : '-' . ($at ?? Carbon::now())->getTimestamp();

        return $this->slugPrefix($lead) . Str::after($event->value, '.') . $moment;
    }

    public function find(Lead $lead, string $slug): ?Message
    {
        return Message::query()
            ->fromApp($lead->app)
            ->where('slug', $slug)
            ->first();
    }

    private function slugPrefix(Lead $lead): string
    {
        return LeadMessageTypeEnum::LEAD_EVENT->value . '-' . $lead->getId() . '-';
    }
}
