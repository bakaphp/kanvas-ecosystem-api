<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Observers;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Actions\CreatePeopleSocialChannelsAction;
use Kanvas\Guild\Customers\Actions\SyncContactChannelsVisibilityAction;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class ContactObserver
{
    public function creating(Contact $contact): void
    {
        $this->cleanValue($contact);
    }

    public function updating(Contact $contact): void
    {
        $this->cleanValue($contact);

        // A verification belongs to the address it proved, not to the row.
        if ($contact->isDirty('value') && ! $contact->isDirty('verified_at')) {
            $contact->verified_at = null;
        }
    }

    public function created(Contact $contact): void
    {
        $this->runWorkflow($contact);
        $this->createSocialChannels($contact);
        $this->syncChannelsVisibility($contact);
        $this->reindexPeople($contact);
    }

    public function updated(Contact $contact): void
    {
        $this->runWorkflow($contact);

        if ($contact->wasChanged(['value', 'contacts_types_id'])) {
            $this->createSocialChannels($contact);
        }

        if ($contact->wasChanged(['value', 'contacts_types_id', 'is_deleted'])) {
            $this->syncChannelsVisibility($contact);
            $this->reindexPeople($contact);
        }
    }

    public function deleted(Contact $contact): void
    {
        $this->syncChannelsVisibility($contact);
        $this->reindexPeople($contact);
    }

    private function cleanValue(Contact $contact): void
    {
        if (empty($contact->value)) {
            return;
        }

        $typeId = (int) $contact->contacts_types_id;

        if (Contact::isPhoneType($typeId)) {
            $contact->value = Contact::cleanPhone($contact->value);
        } elseif (Contact::isEmailType($typeId)) {
            $contact->value = Str::lowerTrim($contact->value);
        }
    }

    private function runWorkflow(Contact $contact): void
    {
        // `people` resolves to null when the person is soft-deleted, which happens on import of
        // historical records that were deleted at the source. A contact with no reachable person
        // has no workflow context, so there is nothing to fire.
        if ($contact->people?->company?->isAIEnabled() !== true) {
            return;
        }

        // This runs inside the save's own transaction, so a rule that throws would undo it: an opt-out too.
        try {
            $contact->fireWorkflow(
                WorkflowEnum::CONTACT_SAVED->value,
                true,
                [
                    'company' => $contact->people->company,
                    'app' => $contact->people->app,
                ]
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A contact added after the lead was pulled has no channel to talk on until the next pull.
     */
    private function createSocialChannels(Contact $contact): void
    {
        if ($contact->people === null) {
            return;
        }

        new CreatePeopleSocialChannelsAction($contact->people)->execute();
    }

    /**
     * An edited contact leaves one address and takes another, so both are settled: the channel of
     * the address it left is hidden unless someone else in the company still has it.
     */
    private function syncChannelsVisibility(Contact $contact): void
    {
        if ($contact->people === null) {
            return;
        }

        $addresses = [
            [(int) $contact->contacts_types_id, (string) $contact->value],
        ];

        if ($contact->wasChanged(['value', 'contacts_types_id'])) {
            $addresses[] = [
                (int) $contact->getOriginal('contacts_types_id'),
                (string) $contact->getOriginal('value'),
            ];
        }

        foreach ($addresses as [$typeId, $value]) {
            new SyncContactChannelsVisibilityAction($contact->people, $typeId, $value)->execute();
        }
    }

    /**
     * Phones and emails are indexed on the person and on each of their leads, and a contact row
     * saving on its own touches neither document.
     */
    private function reindexPeople(Contact $contact): void
    {
        $typeId = (int) $contact->contacts_types_id;

        if ($contact->people === null || (! Contact::isPhoneType($typeId) && ! Contact::isEmailType($typeId))) {
            return;
        }

        $contact->people->searchable();
        $contact->people->leads()->get()->searchable();
    }
}
