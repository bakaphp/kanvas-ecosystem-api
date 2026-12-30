<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Traits;

use Baka\Support\DateHelper;
use Baka\Support\Str;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Read/write of the `follow_up_state` custom field. Consumer model MUST
 * `use HasCustomFields` (provides the `get()` / `set()` this trait depends on).
 */
trait HasFollowUpState
{
    public function getFollowUpStateCount(): int
    {
        return (int) ($this->followUpState()['count'] ?? 0);
    }

    public function getFollowUpLastAt(): ?Carbon
    {
        return DateHelper::tryParseCarbon($this->followUpState()['last_at'] ?? null);
    }

    /**
     * @return string[]
     */
    public function getFollowUpChannelsUsed(): array
    {
        return (array) ($this->followUpState()['channels_used'] ?? []);
    }

    public function getFollowUpLastTemplate(): ?string
    {
        return $this->followUpState()['last_template'] ?? null;
    }

    public function getFollowUpExhaustedAt(): ?Carbon
    {
        return DateHelper::tryParseCarbon($this->followUpState()['exhausted_at'] ?? null);
    }

    public function getFollowUpExhaustedReason(): ?string
    {
        return $this->followUpState()['exhausted_reason'] ?? null;
    }

    public function getFollowUpStageEnteredAt(): ?Carbon
    {
        return DateHelper::tryParseCarbon($this->followUpState()['stage_entered_at'] ?? null);
    }

    public function isFollowUpExhausted(): bool
    {
        return ! empty($this->followUpState()['exhausted_at']);
    }

    public function followUpSilenceMinutesSince(?Carbon $lastInboundAt): int
    {
        $reference = null;
        foreach ([$this->getFollowUpStageEnteredAt(), $this->getFollowUpLastAt(), $lastInboundAt] as $candidate) {
            if ($candidate !== null && ($reference === null || $candidate->greaterThan($reference))) {
                $reference = $candidate;
            }
        }

        $createdAt = $this->created_at;
        $reference ??= $createdAt instanceof DateTimeInterface
            ? Carbon::instance($createdAt)
            : DateHelper::tryParseCarbon($createdAt);

        // Missing or future timestamps must not make a follow-up immediately due.
        return $reference !== null ? max(0, (int) $reference->diffInMinutes(Carbon::now())) : 0;
    }

    /**
     * @param string[] $channelsUsed
     */
    public function bumpFollowUp(array $channelsUsed, ?string $template): void
    {
        $current = $this->followUpState();

        $this->set('follow_up_state', array_merge($current, [
            'count' => ((int) ($current['count'] ?? 0)) + 1,
            'last_at' => Carbon::now()->toIso8601String(),
            'channels_used' => $channelsUsed,
            'last_template' => $template,
        ]));
    }

    public function markFollowUpExhausted(string $reason): void
    {
        $current = $this->followUpState();

        $this->set('follow_up_state', array_merge($current, [
            'exhausted_at' => Carbon::now()->toIso8601String(),
            'exhausted_reason' => $reason,
        ]));
    }

    public function resetFollowUpState(): void
    {
        $this->set('follow_up_state', [
            'count' => 0,
            'channels_used' => [],
            'last_at' => null,
            'last_template' => null,
            'exhausted_at' => null,
            'exhausted_reason' => null,
            'stage_entered_at' => Carbon::now()->toIso8601String(),
        ]);
    }

    public function resumeFollowUp(): void
    {
        $current = $this->followUpState();

        $this->set('follow_up_state', array_merge($current, [
            'count' => 0,
            'channels_used' => [],
            'last_at' => null,
            'last_template' => null,
            'exhausted_at' => null,
            'exhausted_reason' => null,
            'suppressed_until' => null,
        ]));
    }

    /**
     * Holds the follow-ups until a time the other side asked for. A stage change or a reset lifts
     * it, since both rewrite the state.
     *
     * @param DateTimeInterface|null $since when the conversation was read to decide it, so a reply
     *                                      that came in while it was being decided still lifts it
     */
    public function suppressFollowUpUntil(DateTimeInterface $until, ?DateTimeInterface $since = null): void
    {
        $this->set('follow_up_state', array_merge($this->followUpState(), [
            'suppressed_at' => Carbon::instance($since ?? Carbon::now())->toIso8601String(),
            'suppressed_until' => Carbon::instance($until)->toIso8601String(),
        ]));
    }

    /** When the hold in force was set, so a caller can tell what has happened since. Null without one. */
    public function getFollowUpSuppressedSince(): ?Carbon
    {
        $state = $this->followUpState();
        $until = DateHelper::tryParseCarbon($state['suppressed_until'] ?? null);

        return $until?->isFuture() ? DateHelper::tryParseCarbon($state['suppressed_at'] ?? null) : null;
    }

    /**
     * @return array<string, string>
     */
    public function getFollowUpLinks(): array
    {
        $links = $this->get('follow_up_links');

        return is_array($links) ? $links : [];
    }

    /**
     * Replaces the whole map on every touch, so a link the caller stopped sending cannot go out.
     * Only https passes because a customer receives it as is; the key shape and the cap bound what
     * a webhook can write on a lead.
     */
    public function setFollowUpLinks(mixed $links): void
    {
        $valid = [];
        foreach (is_array($links) ? $links : [] as $name => $link) {
            $link = is_string($link) ? Str::trimToNull($link) : null;
            $isHttpsUrl = $link !== null
                && str_starts_with($link, 'https://')
                && filter_var($link, FILTER_VALIDATE_URL) !== false;

            if ($isHttpsUrl && is_string($name) && preg_match('/^\w{1,50}$/', $name) === 1) {
                $valid[$name] = $link;
            }
        }

        $this->set('follow_up_links', array_slice($valid, 0, 20));
    }

    /**
     * @return array<string, mixed>
     */
    private function followUpState(): array
    {
        $raw = $this->get('follow_up_state');

        return is_array($raw) ? $raw : [];
    }
}
