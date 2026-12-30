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
            $readAt = WakeAgentForLedgerEventJob::readAt($evaluation);
            $handoff = $trigger === null ? null : $this->handoff($trigger, $readAt);

            if ($handoff === null) {
                return;
            }

            $handoff->getConnection()->transaction(
                fn () => $this->apply($handoff->refreshForUpdate(), $answer, $readAt)
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function apply(Handoff $handoff, array $answer, CarbonInterface $readAt): void
    {
        // Dropped when a newer reading was already kept, or when it moved since this one was read:
        // that move wakes the agent again, and this verdict is about the stage it left.
        if ($handoff->need_evaluated_at?->greaterThan($readAt) || $handoff->movedAfter($readAt)) {
            return;
        }

        $reason = is_string($answer['reason'] ?? null)
            ? mb_substr($answer['reason'], 0, self::REASON_CHARS)
            : null;
        $handoff->need_met = $answer['need_met'];
        $handoff->need_evaluated_at = $readAt;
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
     * The handoff the agent read (`LeadWakeContextService`): the one a stage change names, else the
     * one that was open when it read the lead.
     */
    private function handoff(Event $trigger, CarbonInterface $readAt): ?Handoff
    {
        $handoffs = Handoff::query()
            ->where('apps_id', $trigger->apps_id)
            ->where('companies_id', $trigger->companies_id)
            ->where('leads_id', $trigger->source_entity_id)
            ->where('is_deleted', 0);

        if (! str_starts_with($trigger->event_type, Handoff::LEDGER_PREFIX)) {
            return $handoffs->isOpenIs(true)->where('created_at', '<=', $readAt)->first();
        }

        return $handoffs->find((int) ($trigger->payload['handoff_id'] ?? 0));
    }
}
