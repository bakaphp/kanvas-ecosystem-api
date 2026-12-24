<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Listeners;

use Kanvas\Guild\Leads\Handoffs\Actions\MoveHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventAppended;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Throwable;

/**
 * A handoff changing stage says what a person did, not that the customer got what they needed. When
 * the agent woken by that change answers `need_met`, its verdict is kept on the handoff. Only kept:
 * a handoff resolved without its need met is not reopened here.
 */
class RecordHandoffNeedEvaluationListener
{
    private const int REASON_CHARS = 500;

    public function handle(LedgerEventAppended $appended): void
    {
        $evaluation = $appended->event;
        $payload = $evaluation->payload ?? [];
        $answer = $payload['answer'] ?? null;

        if ($evaluation->event_type !== WakeAgentForLedgerEventJob::EVALUATED
            || $evaluation->source_entity_type !== Lead::class
            || ! str_starts_with((string) ($payload['event_type'] ?? ''), MoveHandoffAction::EVENT_PREFIX)
            || ! is_array($answer)
            || ! is_bool($answer['need_met'] ?? null)) {
            return;
        }

        // The verdict is extra: failing to keep it must not undo the evaluation already on the ledger.
        try {
            $trigger = $this->trigger($evaluation, (int) ($payload['event_id'] ?? 0));
            $handoff = $this->handoff($evaluation, (int) ($trigger?->payload['handoff_id'] ?? 0));
            $movedTo = $trigger?->payload['to'] ?? null;

            // Evaluations finish in any order. One about a stage the handoff has already left would
            // replace the verdict of the stage it is in now.
            if ($handoff === null || ($movedTo !== null && $movedTo !== $handoff->stage->kind->value)) {
                return;
            }

            $handoff->need_met = $answer['need_met'];
            $handoff->need_evaluated_at = $evaluation->occurred_at ?? now();
            $handoff->need_evaluation = is_string($answer['reason'] ?? null)
                ? mb_substr($answer['reason'], 0, self::REASON_CHARS)
                : null;
            $handoff->saveOrFail();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The stage change the agent was woken about. */
    private function trigger(Event $evaluation, int $triggerId): ?Event
    {
        return Event::query()
            ->where('apps_id', $evaluation->apps_id)
            ->where('companies_id', $evaluation->companies_id)
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $evaluation->source_entity_id)
            ->find($triggerId);
    }

    private function handoff(Event $evaluation, int $handoffId): ?Handoff
    {
        if ($handoffId === 0) {
            return null;
        }

        return Handoff::query()
            ->where('apps_id', $evaluation->apps_id)
            ->where('companies_id', $evaluation->companies_id)
            ->where('leads_id', $evaluation->source_entity_id)
            ->where('is_deleted', 0)
            ->find($handoffId);
    }
}
