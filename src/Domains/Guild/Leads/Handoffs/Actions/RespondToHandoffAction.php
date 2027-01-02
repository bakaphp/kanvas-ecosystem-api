<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResponseEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Users\Models\Users;

/**
 * A person's answer to "did you see this?". Yes acknowledges the handoff, cancel closes it, and no
 * is kept as their answer and moves nothing.
 */
class RespondToHandoffAction
{
    public const string RESPONDED_EVENT = 'lead.handoff.responded';

    public function __construct(
        protected readonly Handoff $handoff,
        protected readonly Users $user,
        protected readonly HandoffResponseEnum $response,
        protected readonly ?string $reason = null,
    ) {
    }

    public function execute(): Handoff
    {
        $participant = $this->handoff->participant($this->user);

        return $this->handoff->getConnection()->transaction(function () use ($participant): Handoff {
            // Checked under the lock and before anything is written: the ledger is on another
            // connection, so an answer refused after its event would leave the event behind.
            if (! $this->handoff->refreshForUpdate()->isOpen()) {
                throw new ValidationException('This handoff is already closed, so the answer was not recorded.');
            }

            $participant->response = $this->response;
            $participant->responded_at = now();
            $participant->saveOrFail();

            $this->handoff->lead->emitLedgerEvent(
                self::RESPONDED_EVENT,
                payload: ['handoff_id' => $this->handoff->getKey(), 'response' => $this->response->value],
                actorType: 'User',
                actorId: $this->user->getId(),
            );

            $stage = $this->handoff->stage->kind;
            $moveTo = match (true) {
                $this->response === HandoffResponseEnum::CANCEL => HandoffStageKindEnum::CANCELLED,
                $this->response === HandoffResponseEnum::YES && $stage === HandoffStageKindEnum::GENERATED
                    => HandoffStageKindEnum::ACKNOWLEDGED,
                default => null,
            };

            if ($moveTo === null) {
                return $this->handoff;
            }

            return new MoveHandoffAction(
                $this->handoff,
                $moveTo,
                $this->user,
                $this->reason
            )->execute();
        });
    }
}
