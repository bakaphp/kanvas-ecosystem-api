<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * A provider took a message for a lead's customer: when it is the first one we sent on that lead,
 * the lead says so and `lead-first-answered` fires. Called beside RememberConversationUsedAction.
 */
final class RecordFirstAnswerAction
{
    /**
     * An older lead may have been answered before this was recorded, and would announce a late
     * message as its first.
     */
    public const string LEADS_SINCE = '2026-12-24 00:00:00';

    public function __construct(
        private readonly Delivery $delivery,
    ) {
    }

    public function execute(Message $message): void
    {
        // The message is out: what is recorded about it never tells the caller it was not.
        try {
            $this->record($message);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function record(Message $message): void
    {
        $request = $this->delivery->request;

        if (
            $this->delivery->accepted_at === null
            || $request->people_id === null
            || $request->tag === Communication::OPT_OUT_CONFIRMATION
            || $request->campaign_recipient_id !== null
            || $request->lead_campaigns_id !== null
        ) {
            return;
        }

        $lead = $request->lead ?? $message->entity(Lead::class);

        if (! $lead instanceof Lead || Carbon::parse($lead->created_at)->lt(self::LEADS_SINCE)) {
            return;
        }

        $answer = FirstAnswer::of($message, $request->sender);

        if ($lead->markFirstAnswered($answer)) {
            $lead->announceFirstAnswer($answer);
        }
    }
}
