<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Guild\Customers\Models\Contact;

/**
 * Emails stored as typed before `ContactObserver` lowercased them. Saved through Eloquent so the
 * search index and report rows follow. A row whose lowercase form is another contact of the same
 * person is removed instead, and its opt-out moves to the survivor.
 */
class LowercaseContactEmailsAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly ?CompanyInterface $company = null,
        private readonly bool $apply = false,
    ) {
    }

    /**
     * @return array{found: int, lowercased: int, duplicates_removed: int}
     */
    public function execute(): array
    {
        $result = ['found' => 0, 'lowercased' => 0, 'duplicates_removed' => 0];

        $this->mixedCaseEmails()->chunkById(500, function ($contacts) use (&$result): void {
            foreach ($contacts as $contact) {
                $result['found']++;
                $clean = Contact::cleanEmail($contact->value);
                $twin = $this->twinOf($contact, $clean);

                if ($twin !== null) {
                    $result['duplicates_removed']++;

                    if ($this->apply) {
                        if ($contact->isOptedOut() && ! $twin->isOptedOut()) {
                            $twin->opOut();
                        }

                        $contact->delete();
                    }

                    continue;
                }

                $result['lowercased']++;

                if ($this->apply) {
                    $contact->value = $clean;
                    $contact->save();
                }
            }
        }, 'peoples_contacts.id', 'id');

        return $result;
    }

    private function mixedCaseEmails(): Builder
    {
        return Contact::query()
            ->select('peoples_contacts.*')
            ->join('peoples', 'peoples.id', '=', 'peoples_contacts.peoples_id')
            ->where('peoples.apps_id', $this->app->getId())
            ->when($this->company !== null, fn (Builder $query) => $query->where('peoples.companies_id', $this->company->getId()))
            ->whereIn('peoples_contacts.contacts_types_id', Contact::EMAIL_TYPES)
            ->whereRaw('BINARY peoples_contacts.value <> LOWER(TRIM(peoples_contacts.value))');
    }

    private function twinOf(Contact $contact, string $clean): ?Contact
    {
        return Contact::query()
            ->where('peoples_id', $contact->peoples_id)
            ->where('contacts_types_id', $contact->contacts_types_id)
            ->where('id', '!=', $contact->getId())
            ->whereRaw('BINARY value = ?', [$clean])
            ->first();
    }
}
