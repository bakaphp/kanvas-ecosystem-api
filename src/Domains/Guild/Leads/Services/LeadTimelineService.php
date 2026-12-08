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
    public function __construct(
        private readonly Lead $lead,
    ) {
    }

    public function isEnabled(): bool
    {
        return (bool) $this->lead->company->get(ConfigurationEnum::LEAD_TIMELINE_EVENTS_ENABLED->value, false);
    }

    /**
     * What the lead's own columns can date: it opened when it was created, and it closed at its
     * closed_at. A reopening is not stored anywhere, and neither is the closing of a lead closed
     * before closed_at existed (TracksClosedAt), so neither can be written after the fact.
     *
     * @return list<array{0: LeadTimelineEventEnum, 1: Carbon|null}>
     */
    public function datedEvents(): array
    {
        $events = [[LeadTimelineEventEnum::OPENED, $this->lead->created_at]];

        if ($this->lead->closed_at !== null) {
            $events[] = [LeadTimelineEventEnum::CLOSED, $this->lead->closed_at];
        }

        return $events;
    }

    /**
     * The buyer and every co-buyer, once each.
     *
     * @return Collection<int, People>
     */
    public function people(): Collection
    {
        return collect([$this->lead->people])
            ->merge($this->lead->participants()->notDeleted()->with('people')->get()->pluck('people'))
            ->filter()
            ->unique(fn (People $people) => $people->getId())
            ->values();
    }

    /**
     * @return Collection<int, Message>
     */
    public function events(): Collection
    {
        return Message::query()
            ->fromApp($this->lead->app)
            ->where('slug', 'like', $this->slugPrefix() . '%')
            ->get();
    }

    /**
     * Opening happens once per lead; closing and reopening can repeat, so they carry the moment they happened.
     */
    public function slugFor(LeadTimelineEventEnum $event, ?Carbon $at = null): string
    {
        $moment = $event === LeadTimelineEventEnum::OPENED
            ? ''
            : '-' . ($at ?? Carbon::now())->getTimestamp();

        return $this->slugPrefix() . Str::after($event->value, '.') . $moment;
    }

    public function find(string $slug): ?Message
    {
        return Message::query()
            ->fromApp($this->lead->app)
            ->where('slug', $slug)
            ->first();
    }

    private function slugPrefix(): string
    {
        return LeadMessageTypeEnum::LEAD_EVENT->value . '-' . $this->lead->getId() . '-';
    }
}
