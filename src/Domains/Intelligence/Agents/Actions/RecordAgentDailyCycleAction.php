<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentDailyCycle;
use Kanvas\Intelligence\Agents\Models\AgentSleepPhase;
use Kanvas\NervousSystem\Ledger\Models\Event;
use RuntimeException;

class RecordAgentDailyCycleAction
{
    public function __construct(
        protected readonly Agent $agent,
        protected readonly Carbon $cycleDate,
    ) {
    }

    public function execute(): AgentDailyCycle
    {
        $dayStart = $this->cycleDate->copy()->startOfDay();
        $dayEnd = $this->cycleDate->copy()->endOfDay();
        $previousNightStart = $dayStart->copy()->subHours(12);

        $events = $this->fetchEvents($previousNightStart, $dayEnd);

        $stateTransitions = $this->stateTransitionTimestamps($events);
        $proactive = $this->countByPrefix($events, 'agent.initiated.');
        $eventsProcessed = $events->count();

        $cycle = AgentDailyCycle::firstOrNew([
            'agent_id' => $this->agent->getId(),
            'cycle_date' => $this->cycleDate->toDateString(),
        ]);
        $cycle->fill([
            'apps_id' => $this->agent->apps_id,
            'companies_id' => $this->agent->companies_id,
            'awake_started_at' => $stateTransitions['woke_at'],
            'awake_ended_at' => $stateTransitions['next_slept_at'],
            'sleep_started_at' => $stateTransitions['slept_at'],
            'sleep_ended_at' => $stateTransitions['woke_at'],
            'awake_duration_minutes' => $stateTransitions['awake_minutes'],
            'sleep_duration_minutes' => $stateTransitions['sleep_minutes'],
            'proactive_actions_count' => $proactive,
            'events_processed_count' => $eventsProcessed,
            'is_deleted' => false,
        ]);

        // The nightly summary owns these. Written here only as the stand-in for a day it has not
        // reached (or will skip, having no conversations); a re-run must not wipe what it wrote.
        if (! $cycle->isSummarized()) {
            $cycle->fill([
                'morning_briefing' => $this->composeBriefing($eventsProcessed, $this->countSleepPhases($events)),
                'proposed_actions' => [],
                'skills_emerged' => [],
                'self_improvement_score' => $this->scoreImprovement($proactive),
                'signed_by_text' => sprintf('— %s, signing in', $this->agent->name),
            ]);
        }

        $cycle->saveOrFail();

        $this->rebuildSleepPhases($cycle, $events);

        $reloaded = $cycle->fresh(['phases']);
        if ($reloaded === null) {
            throw new RuntimeException('Daily cycle vanished between write and reload');
        }

        return $reloaded;
    }

    /**
     * @return Collection<int, Event>
     */
    private function fetchEvents(Carbon $from, Carbon $to): Collection
    {
        return Event::query()
            ->where('apps_id', $this->agent->apps_id)
            ->where('companies_id', $this->agent->companies_id)
            ->where('actor_type', 'Agent')
            ->where('actor_id', $this->agent->getId())
            ->whereBetween('occurred_at', [$from, $to])
            ->orderBy('occurred_at')
            ->get(['event_type', 'status', 'payload', 'occurred_at']);
    }

    /**
     * @param  Collection<int, Event>  $events
     * @return array{woke_at: ?Carbon, slept_at: ?Carbon, next_slept_at: ?Carbon, awake_minutes: int, sleep_minutes: int}
     */
    private function stateTransitionTimestamps(Collection $events): array
    {
        $wokeAt = null;
        $sleptAt = null;
        $nextSleptAt = null;

        foreach ($events as $event) {
            if ($event->event_type === 'agent.woke' && $wokeAt === null) {
                $wokeAt = Carbon::parse($event->occurred_at);
            }
            if ($event->event_type === 'agent.slept') {
                $ts = Carbon::parse($event->occurred_at);
                if ($wokeAt === null && $sleptAt === null) {
                    $sleptAt = $ts;
                } elseif ($wokeAt !== null && $ts->gt($wokeAt)) {
                    $nextSleptAt = $ts;
                }
            }
        }

        // Durations are persisted in unsignedInteger columns — clamp to 0 so a
        // future-dated wake event (test fixtures, clock skew) or any signed
        // diff quirk can never reach the DB as a negative.
        $sleepMinutes = ($sleptAt && $wokeAt && $wokeAt->gt($sleptAt))
            ? (int) max(0, $sleptAt->diffInMinutes($wokeAt))
            : 0;
        $awakeMinutes = match (true) {
            $wokeAt && $nextSleptAt && $nextSleptAt->gt($wokeAt) => (int) max(0, $wokeAt->diffInMinutes($nextSleptAt)),
            $wokeAt && $wokeAt->lt(now()) => (int) max(0, $wokeAt->diffInMinutes(now())),
            default => 0,
        };

        return [
            'woke_at' => $wokeAt,
            'slept_at' => $sleptAt,
            'next_slept_at' => $nextSleptAt,
            'awake_minutes' => $awakeMinutes,
            'sleep_minutes' => $sleepMinutes,
        ];
    }

    /**
     * @param Collection<int, Event> $events
     */
    private function countByPrefix(Collection $events, string $prefix): int
    {
        return $events->filter(fn (Event $e): bool => str_starts_with($e->event_type, $prefix))->count();
    }

    /**
     * @param Collection<int, Event> $events
     */
    private function countSleepPhases(Collection $events): int
    {
        return $events->filter(fn (Event $e): bool => $e->event_type === 'agent.sleep.phase_started')->count();
    }

    private function composeBriefing(int $eventsProcessed, int $phaseCount): ?string
    {
        // A null briefing is what keeps a quiet day out of the daily-learning digest.
        if ($eventsProcessed === 0) {
            return null;
        }

        return sprintf(
            'Good morning. Last cycle I processed %d events across %d sleep phase%s.',
            $eventsProcessed,
            $phaseCount,
            $phaseCount === 1 ? '' : 's',
        );
    }

    /**
     * Each proactive action is worth 0.001, bounded at 0.5 to keep daily deltas believable. Skills
     * count only in the nightly summary's own score.
     */
    private function scoreImprovement(int $proactive): float
    {
        return min(0.5, round($proactive * 0.001, 3));
    }

    /**
     * @param Collection<int, Event> $events
     */
    private function rebuildSleepPhases(AgentDailyCycle $cycle, Collection $events): void
    {
        // Hard delete — SoftDeletesTrait would only flip is_deleted, leaving
        // stale rows behind that would double up on every cron re-run.
        DB::connection('intelligence')
            ->table('agent_sleep_phases')
            ->where('agent_daily_cycle_id', $cycle->getKey())
            ->delete();

        $phaseEvents = $events
            ->filter(fn (Event $e): bool => $e->event_type === 'agent.sleep.phase_started')
            ->values();
        $count = $phaseEvents->count();

        foreach ($phaseEvents as $i => $event) {
            $payload = is_array($event->payload) ? $event->payload : [];
            $phase = (string) ($payload['phase'] ?? 'light');
            $startedAt = Carbon::parse($event->occurred_at);
            $endedAt = $i + 1 < $count
                ? Carbon::parse($phaseEvents[$i + 1]->occurred_at)
                : ($cycle->sleep_ended_at ?? $startedAt);
            $duration = (int) max(0, $startedAt->diffInMinutes($endedAt));

            AgentSleepPhase::create([
                'apps_id' => $this->agent->apps_id,
                'agent_daily_cycle_id' => $cycle->getKey(),
                'agent_id' => $this->agent->getId(),
                'phase' => $phase,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'duration_minutes' => $duration,
                'outcome_summary' => (string) ($payload['outcome'] ?? ''),
                'payload' => $payload,
                'is_deleted' => false,
            ]);
        }
    }
}
