<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Actions;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResolutionTimingEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Users\Models\Users;

/**
 * Moves a handoff to another stage of its pipeline. Every move is written on the lead's ledger, which
 * is the handoff's history.
 */
class MoveHandoffAction
{
    public const string EVENT_PREFIX = Handoff::LEDGER_PREFIX;

    /** What `close_reason` holds. */
    private const int REASON_CHARS = 255;

    /**
     * @param Users|null $by nobody when the system moves it (a closed lead, an agent's verdict)
     * @param int|null $messageId the message that shows the move, when one does
     */
    public function __construct(
        protected readonly Handoff $handoff,
        protected readonly HandoffStageKindEnum $to,
        protected readonly ?Users $by = null,
        protected readonly ?string $reason = null,
        protected readonly ?int $messageId = null,
    ) {
    }

    public function execute(): Handoff
    {
        if ($this->by !== null) {
            $this->handoff->participant($this->by);
        }

        // The stage is read again under a lock, so two people answering at once cannot both move it
        // from the same stage, and a move the ledger could not record is not kept.
        return $this->handoff->getConnection()->transaction(function (): Handoff {
            Handoff::query()->whereKey($this->handoff->getKey())->lockForUpdate()->first();
            $this->handoff->refresh();

            return $this->move();
        });
    }

    private function move(): Handoff
    {
        $from = $this->handoff->stage->kind;

        if (! $from->canMoveTo($this->to)) {
            throw new ValidationException(
                'A handoff in ' . $from->value . ' cannot move to ' . $this->to->value . '.'
            );
        }

        $now = now();
        $reason = Str::trimToNull($this->reason);
        $reason = $reason === null ? null : mb_substr($reason, 0, self::REASON_CHARS);
        $this->handoff->handoff_pipeline_stage_id = $this->handoff->pipeline->stageOf($this->to)->getKey();
        $this->handoff->{$this->to->timestampColumn()} = $now;

        // A stage skipped on the way keeps its time empty: that nobody marked it is part of the record.
        if ($this->to === HandoffStageKindEnum::RESOLVED) {
            $lateBy = $this->handoff->due_at !== null && $now->greaterThan($this->handoff->due_at)
                ? max(1, (int) ceil($this->handoff->due_at->diffInSeconds($now) / 60))
                : null;
            $this->handoff->resolution_timing = $lateBy === null
                ? HandoffResolutionTimingEnum::ON_TIME
                : HandoffResolutionTimingEnum::LATE;
            $this->handoff->late_by_minutes = $lateBy;
        }

        if ($this->to->closes()) {
            $this->handoff->open_key = null;
            $this->handoff->closed_by_users_id = $this->by?->getId();
            $this->handoff->close_reason = $reason;
        }

        $this->handoff->saveOrFail();
        $this->handoff->unsetRelation('stage');

        $this->handoff->lead->emitLedgerEvent(
            self::EVENT_PREFIX . $this->to->value,
            payload: [
                'handoff_id' => $this->handoff->getKey(),
                'from' => $from->value,
                'to' => $this->to->value,
                'by_user_id' => $this->by?->getId(),
                'resolution_timing' => $this->handoff->resolution_timing?->value,
                'late_by_minutes' => $this->handoff->late_by_minutes,
                'reason' => $reason,
                'message_id' => $this->messageId,
            ],
            actorType: $this->by !== null ? 'User' : 'System',
            actorId: $this->by?->getId(),
        );

        return $this->handoff;
    }
}
