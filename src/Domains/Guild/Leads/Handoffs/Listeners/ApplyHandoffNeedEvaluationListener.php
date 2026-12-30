<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Listeners;

use Carbon\CarbonInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Actions\MoveHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffSettingService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventAppended;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Throwable;

/**
 * A handoff changing stage, or a person writing, says what was done, not that the customer got what
 * they needed. When the agent woken by it answers `need_met`, its verdict is kept on the handoff.
 *
 * A company that lets the agent resolve (`handoff_agent_resolves`) also has the handoff follow the
 * verdict: a met need resolves it, and `action_taken` moves it there. A handoff resolved by a person
 * without its need met is never reopened here.
 */
class ApplyHandoffNeedEvaluationListener
{
    private const int REASON_CHARS = 500;

    public function handle(LedgerEventAppended $appended): void
    {
        $evaluation = $appended->event;
        $payload = $evaluation->payload ?? [];
        $answer = $payload['answer'] ?? null;

        if ($evaluation->event_type !== WakeAgentForLedgerEventJob::EVALUATED
            || $evaluation->source_entity_type !== Lead::class
            || ! is_array($answer)
            || ! is_bool($answer['need_met'] ?? null)) {
            return;
        }

        // The verdict is extra: failing to keep it must not undo the evaluation already on the ledger.
        try {
            $trigger = $this->trigger($evaluation, (int) ($payload['event_id'] ?? 0));
            $handoff = $trigger === null ? null : $this->handoff($trigger);

            if ($handoff === null) {
                return;
            }

            $handoff->getConnection()->transaction(
                fn () => $this->apply($handoff->refreshLocked(), $answer, $evaluation->occurred_at ?? now())
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function apply(Handoff $handoff, array $answer, CarbonInterface $evaluatedAt): void
    {
        // Evaluations finish in any order: one older than the verdict already kept is dropped.
        if ($handoff->need_evaluated_at?->greaterThan($evaluatedAt)) {
            return;
        }

        $reason = is_string($answer['reason'] ?? null)
            ? mb_substr($answer['reason'], 0, self::REASON_CHARS)
            : null;
        $handoff->need_met = $answer['need_met'];
        $handoff->need_evaluated_at = $evaluatedAt;
        $handoff->need_evaluation = $reason;
        $handoff->saveOrFail();

        $this->follow($handoff, $answer, $reason);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function follow(Handoff $handoff, array $answer, ?string $reason): void
    {
        $to = match (true) {
            $answer['need_met'] => HandoffStageKindEnum::RESOLVED,
            ($answer['action_taken'] ?? null) === true => HandoffStageKindEnum::ACTION_TAKEN,
            default => null,
        };

        if ($to === null
            || ! $handoff->stage->kind->canMoveTo($to)
            || ! HandoffSettingService::isOn($handoff->lead, HandoffSettingService::AGENT_RESOLVES, default: false)) {
            return;
        }

        try {
            new MoveHandoffAction(handoff: $handoff, to: $to, reason: $reason)->execute();
        } catch (ValidationException) {
            // A person moved it while the agent was deciding: theirs stands.
        }
    }

    /** What the agent was woken about. */
    private function trigger(Event $evaluation, int $triggerId): ?Event
    {
        return Event::query()
            ->where('apps_id', $evaluation->apps_id)
            ->where('companies_id', $evaluation->companies_id)
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $evaluation->source_entity_id)
            ->find($triggerId);
    }

    /**
     * The handoff a stage change names, as long as it is still in that stage: a verdict about a
     * stage it has left would replace the one of the stage it is in now. For anything else that
     * happened on the lead, the handoff that was already waiting when it happened.
     */
    private function handoff(Event $trigger): ?Handoff
    {
        $handoffs = Handoff::query()
            ->where('apps_id', $trigger->apps_id)
            ->where('companies_id', $trigger->companies_id)
            ->where('leads_id', $trigger->source_entity_id)
            ->where('is_deleted', 0);

        if (! str_starts_with($trigger->event_type, Handoff::LEDGER_PREFIX)) {
            return $handoffs->isOpenIs(true)->where('created_at', '<=', $trigger->occurred_at)->first();
        }

        $handoff = $handoffs->find((int) ($trigger->payload['handoff_id'] ?? 0));
        $movedTo = $trigger->payload['to'] ?? null;

        return $handoff === null || ($movedTo !== null && $movedTo !== $handoff->stage->kind->value)
            ? null
            : $handoff;
    }
}
