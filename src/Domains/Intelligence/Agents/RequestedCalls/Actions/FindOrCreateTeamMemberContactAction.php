<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls\Actions;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleData;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Intelligence\Agents\Support\CompanyTeam;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;

/**
 * The company's contact record for a colleague, so a call to them goes through the same requested-call
 * pipeline as any other (daily limit, do-not-contact, brief, outcome, transcript all live on People):
 * the contact with the member's email, else one with their profile phone, else a new one made from
 * their profile (name, email, phone). Found first, so it is created once per colleague. The new
 * contact fires no workflows: it is a teammate, not a lead. A found contact without the profile
 * phone gets it as a cell phone: the call dials that number, and a call back from it should land on
 * the same contact.
 */
class FindOrCreateTeamMemberContactAction
{
    public function __construct(
        private readonly Users $member,
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly Users $createdBy,
    ) {
    }

    public function execute(): People
    {
        $email = Str::trimToNull($this->member->email);
        $phone = CompanyTeam::phoneOf($this->member);

        $existing = $this->byEmail($email) ?? $this->byPhone($phone);
        if ($existing !== null) {
            $this->addPhone($existing, $phone);

            return $existing;
        }

        $contacts = [];
        if ($email !== null) {
            $contacts[] = ['value' => $email, 'contacts_types_id' => ContactTypeEnum::EMAIL->value, 'weight' => 0];
        }
        if ($phone !== null) {
            $contacts[] = ['value' => $phone, 'contacts_types_id' => ContactTypeEnum::CELLPHONE->value, 'weight' => 0];
        }

        $create = new CreatePeopleAction(new PeopleData(
            app: $this->app,
            branch: $this->company->defaultBranch,
            user: $this->createdBy,
            firstname: Str::trimToNull($this->member->firstname) ?? (string) $this->member->displayname,
            contacts: Contact::collect($contacts, DataCollection::class),
            address: Address::collect([], DataCollection::class),
            lastname: Str::trimToNull($this->member->lastname),
        ));
        $create->runWorkflow = false;

        return $create->execute();
    }

    /**
     * The profile phone on the contact, unless one of its contacts already has those digits.
     */
    private function addPhone(People $people, ?string $phone): void
    {
        $digits = Str::phoneSearchTerms($phone);
        if ($phone === null || $digits === []) {
            return;
        }

        $known = $people->contacts()
            ->whereIn('contacts_types_id', [
                ContactTypeEnum::PHONE->value,
                ContactTypeEnum::CELLPHONE->value,
                ContactTypeEnum::WORK_PHONE->value,
            ])
            ->pluck('value')
            ->contains(
                fn (mixed $value): bool => array_intersect(Str::phoneSearchTerms((string) $value), $digits) !== []
            );
        if ($known) {
            return;
        }

        $people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => $phone,
            'weight' => 0,
        ]);
    }

    private function byEmail(?string $email): ?People
    {
        return $email !== null ? PeoplesRepository::getByEmail($email, $this->company, $this->app) : null;
    }

    private function byPhone(?string $phone): ?People
    {
        $digits = Str::phoneSearchTerms($phone);
        if ($digits === []) {
            return null;
        }

        return PeoplesRepository::getByPhoneNumber($this->app, $this->company, $digits)
            ->orderBy('id')
            ->first();
    }
}
