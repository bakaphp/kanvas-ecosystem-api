<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Actions;

use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmConsent;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;

/**
 * A channel the CRM says the customer declined opts out that channel's contacts and nothing else:
 * not the person, not their leads. It runs after the contacts exist so one this same request added
 * is covered, and it only ever opts out: a channel the CRM does not flag is left as it is. A
 * failure is not swallowed, since a missed opt-out leaves that channel contactable; the request
 * can be sent again.
 */
class ApplyCrmChannelOptOutsAction
{
    public function __construct(
        protected readonly People $people,
        protected readonly ?CrmConsent $consent
    ) {
    }

    public function execute(): void
    {
        $optOut = $this->consent?->opt_out;

        if ($optOut?->email && $this->people->optOutEmailContacts() > 0) {
            $this->record('email', 'email');
        }

        if ($optOut?->phone && $this->people->optOutPhoneContacts() > 0) {
            $this->record('text messages', 'phone');
        }
    }

    private function record(string $declined, string $contacts): void
    {
        new RecordPeopleNoteAction($this->people)->recordAiControl(
            sprintf(
                'The CRM reports the customer declined %s: their %s contacts were opted out.',
                $declined,
                $contacts
            ),
        );
    }
}
