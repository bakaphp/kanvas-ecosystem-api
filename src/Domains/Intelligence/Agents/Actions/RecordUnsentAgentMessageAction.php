<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Intelligence\Agents\Exceptions\AgentMessageNotSentException;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Notifications\LeadNotification;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Throwable;

/**
 * What an agent wrote in place of a customer message, kept where the people who work the record read
 * it. A note and not a private row of the channel: the agent's history replays every row of a channel
 * type as something it said to the customer, and never a note.
 */
final class RecordUnsentAgentMessageAction
{
    public function __construct(
        private readonly Lead|People $record,
    ) {
    }

    /**
     * @param string $what the message that was not sent, as the note names it ("First sms message")
     *
     * @return bool whether follow-up was turned off. Only when the customer asked not to be
     *              contacted: any other reason (nothing to add, a person should call first) is about
     *              this message, not about the lead.
     */
    public function execute(string $what, AgentMessageNotSentException $notSent, string $tag): bool
    {
        $notes = $this->record instanceof Lead
            ? new RecordLeadNoteAction($this->record)
            : new RecordPeopleNoteAction($this->record);

        $notes->execute(
            body: sprintf('%s not sent. %s', $what, $notSent->getMessage())
                . ($notSent->decision === null ? ' It wrote: "' . $notSent->answer . '"' : ''),
            tag: $tag,
            isPublic: false,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
        );

        $turnOffFollowUp = $this->record instanceof Lead
            && ($notSent->decision?->customerAskedNoContact ?? false)
            && ! new LeadFollowUpEligibilityService()->aiFollowUpDisabled($this->record);

        if ($turnOffFollowUp) {
            new ApplyAiModeAction($this->record, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
        }

        return $turnOffFollowUp;
    }

    /**
     * Only a lead has an owner to tell.
     */
    public function tellTheOwner(string $title, string $message): void
    {
        if (! $this->record instanceof Lead) {
            return;
        }

        try {
            new NotifyLeadStakeholdersService(
                $this->record,
                new LeadNotification(
                    lead: $this->record,
                    message: $message,
                    enabledChannels: ['mail', 'push'],
                    title: $title,
                )
            )->owner();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
