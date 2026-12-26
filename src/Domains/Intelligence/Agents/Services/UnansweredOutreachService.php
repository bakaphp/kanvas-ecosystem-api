<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\RecordUnsentAgentMessageAction;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Social\Messages\Models\Message;

/**
 * How long agents have been writing to a customer who does not answer. A scheduled task has no end of its own, so
 * without this one that says "every day until they reply" writes for ever. Built before the send it is asked about.
 */
final class UnansweredOutreachService
{
    /** Days written with no reply after which the lead's owner is asked whether to stop. */
    private const array ASK_OWNER_ON_DAYS = [7, 14];

    private const int LAST_DAY = 20;

    /** When the owner was told it stopped: a reply after that makes it a new count. */
    private const string STOPPED_TOLD_AT = 'unanswered_outreach_stopped_told_at';

    /** @var Collection<int, Message> */
    private readonly Collection $unanswered;

    private readonly ?Carbon $lastReplyAt;

    private readonly int $daysBeforeToday;

    private readonly bool $writtenToday;

    public function __construct(
        private readonly Lead $lead,
    ) {
        $this->lastReplyAt = new LeadFollowUpEligibilityService()->getLastInboundAt($lead);
        $this->unanswered = $this->sentSinceLastReply();

        $timezone = $lead->company->getTimezoneOrUtc();
        $today = now($timezone)->toDateString();
        $days = $this->unanswered
            ->map(fn (Message $message): string => $message->created_at->copy()->setTimezone($timezone)->toDateString())
            ->unique();
        $this->writtenToday = $days->contains($today);
        $this->daysBeforeToday = $days->reject($today)->count();
    }

    /**
     * Why this message must not go out, told to the agent; null when it may.
     */
    public function refusal(string $text, string $recipient): ?string
    {
        if ($this->daysBeforeToday >= self::LAST_DAY) {
            $this->tellTheOwnerItStopped();

            return 'Not sent: this customer was written to on ' . $this->daysBeforeToday . ' days and never replied, '
                . 'so the follow-up is over and the salesperson was told. Do not try another channel. '
                . 'Cancel the scheduled task that asked for this message.';
        }

        $sameText = $this->unanswered->contains(
            fn (Message $message): bool => ($message->getMessage()['chat_jid'] ?? null) === $recipient
                && Str::lowerTrim($message->contentText()) === Str::lowerTrim($text)
        );

        return $sameText
            ? 'Not sent: this customer already got this exact message and did not reply. Write a different one.'
            : null;
    }

    /**
     * Once a day: the text and the email of one day are one touch.
     */
    public function tellTheOwnerWhenDue(): void
    {
        if ($this->writtenToday) {
            return;
        }

        $day = $this->daysBeforeToday + 1;

        if ($day === self::LAST_DAY) {
            $this->tellTheOwnerItStopped();
        }

        if (in_array($day, self::ASK_OWNER_ON_DAYS, true)) {
            $this->tellTheOwner(
                'No reply after ' . $day . ' days',
                'was written to on ' . $day . ' days and has not replied. Should we stop? '
                    . 'If so, tell your assistant to cancel the follow-up. Otherwise it continues, up to ' . self::LAST_DAY . ' days.'
            );
        }
    }

    /**
     * Also from the refusal: a customer already past the last day when this limit arrived never had a last send.
     */
    private function tellTheOwnerItStopped(): void
    {
        $toldAt = $this->lead->get(self::STOPPED_TOLD_AT);

        if ($toldAt && ($this->lastReplyAt === null || $this->lastReplyAt->lt(Carbon::parse($toldAt)))) {
            return;
        }

        $this->lead->set(self::STOPPED_TOLD_AT, now()->toDateTimeString());
        $this->tellTheOwner(
            'Follow-up stopped: no reply',
            'was written to on ' . self::LAST_DAY . ' days or more and has not replied, so the scheduled messages have '
                . 'stopped. To continue, ask your assistant to set a follow-up plan on this lead.'
        );
    }

    private function tellTheOwner(string $title, string $whatHappened): void
    {
        new RecordUnsentAgentMessageAction($this->lead)->tellTheOwner(
            $title,
            ($this->lead->people?->name ?? 'This customer') . ' ' . $whatHappened
        );
    }

    /**
     * @return Collection<int, Message>
     */
    private function sentSinceLastReply(): Collection
    {
        if ($this->lead->people === null) {
            return new Collection();
        }

        $channelIds = new LeadFollowUpEligibilityService()->personChannelIds(
            $this->lead->people->getId(),
            (int) $this->lead->apps_id,
            (int) $this->lead->companies_id
        );

        return Message::query()
            ->fromApp($this->lead->app)
            ->fromCompany($this->lead->company)
            ->notDeleted()
            ->whereHas('channels', fn ($query) => $query->whereIn('channels.id', $channelIds))
            ->where('message->from_ia', true)
            ->where('is_public', 1)
            ->where('is_locked', 0)
            ->when($this->lastReplyAt, fn ($query) => $query->where('created_at', '>', $this->lastReplyAt))
            ->get();
    }
}
