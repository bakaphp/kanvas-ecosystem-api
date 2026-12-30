<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Listeners;

use Baka\Support\Str;
use Carbon\CarbonInterface;
use Kanvas\Guild\Leads\Handoffs\Actions\OpenHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffSettingService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Actions\HandOffAction;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventAppended;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Throwable;

/**
 * The handoff the conversation needed and its agent never asked for: when the handoff agent answers
 * that a person has to step in, a company that lets it act (`handoff_agent_opens`) gets the handoff
 * opened and its people notified. Without the setting the answer stays an observation on the ledger.
 */
class OpenHandoffFromEvaluationListener
{
    /** How long a person's "not needed" holds for the same need. */
    private const int CANCELLED_NEED_DAYS = 7;

    public function handle(LedgerEventAppended $appended): void
    {
        $evaluation = $appended->event;
        $answer = $evaluation->payload['answer'] ?? null;

        if ($evaluation->event_type !== WakeAgentForLedgerEventJob::EVALUATED
            || $evaluation->source_entity_type !== Lead::class
            || ! is_array($answer)
            || ($answer['handoff'] ?? null) !== true) {
            return;
        }

        // The evaluation is already on the ledger: a handoff that fails to open must not undo it.
        try {
            $lead = Lead::query()
                ->where('apps_id', $evaluation->apps_id)
                ->where('companies_id', $evaluation->companies_id)
                ->notDeleted()
                ->find($evaluation->source_entity_id);

            // A closed lead has nobody waiting on the company.
            if ($lead === null
                || ! $lead->hasOpenLeadStatus()
                || ! HandoffSettingService::isOn($lead, HandoffSettingService::AGENT_OPENS, default: false)
                || $this->alreadySettled(
                    $lead,
                    Str::trimmedStringOrNull($answer['need'] ?? null),
                    WakeAgentForLedgerEventJob::readAt($evaluation)
                )) {
                return;
            }

            new HandOffAction(
                lead: $lead,
                app: $lead->app,
                params: array_filter([
                    'need' => Str::trimmedStringOrNull($answer['need'] ?? null),
                    'urgency' => Str::trimmedStringOrNull($answer['urgency'] ?? null),
                    'due_at' => Str::trimmedStringOrNull($answer['due_at'] ?? null),
                    'conversation_summary' => Str::trimmedStringOrNull($answer['reason'] ?? null)
                        ?? 'The conversation needs a person of the team.',
                ]),
                // A lead handed off before only reaches its owner again as a resend.
                resend: (bool) $lead->get(ConfigurationEnum::AGENT_HAND_OFF->value),
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * One handoff per incident: nothing new while one waits on a person or when one was closed after
     * the agent read the conversation, which it could not know, and a need a person just
     * cancelled is not asked for again by the next message of the same conversation. Always a human
     * handoff: the other types change the lead, and that is not the agent's answer to decide.
     */
    private function alreadySettled(Lead $lead, ?string $need, CarbonInterface $readAt): bool
    {
        if (Handoff::openFor($lead) !== null) {
            return true;
        }

        $last = $lead->handoffs()->orderByDesc('id')->first();

        if ($last?->movedAfter($readAt)) {
            return true;
        }

        return $last !== null
            && $need !== null
            && $last->stage->kind === HandoffStageKindEnum::CANCELLED
            && $last->closed_by_users_id !== null
            && $last->cancelled_at?->greaterThan(now()->subDays(self::CANCELLED_NEED_DAYS))
            && mb_strtolower((string) $last->need) === mb_strtolower(mb_substr($need, 0, OpenHandoffAction::NEED_CHARS));
    }
}
