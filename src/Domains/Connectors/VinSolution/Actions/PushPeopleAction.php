<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Connectors\SalesAssist\Enums\PeopleCustomFieldEnum;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Services\ConsentSyncService;
use Kanvas\Connectors\VinSolution\Services\ContactService;
use Kanvas\Connectors\VinSolution\Support\Address;
use Kanvas\Connectors\VinSolution\Support\Phone;
use Kanvas\Guild\Customers\DataTransferObject\DriverLicense;
use Kanvas\Guild\Customers\Models\Address as PeopleAddress;
use Kanvas\Guild\Customers\Models\Contact as CustomerContact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;

class PushPeopleAction
{
    private const string VIN_SOLUTION_DATE_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    protected ClientCredential $vinCredential;

    /**
     * A lead's push hands in its own credential: a co-buyer's person can belong to a user with no
     * VinSolution id, and asking for user 0 is a 404.
     */
    public function __construct(
        protected People $people,
        ?ClientCredential $vinCredential = null,
    ) {
        $this->vinCredential = $vinCredential ?? ClientCredential::get(
            $this->people->company,
            $this->people->user,
            $this->people->app
        );
    }

    /**
     * Execute the action to push the person to VinSolutions.
     */
    public function execute(): Contact
    {
        try {
            return $this->syncContact();
        } catch (ClientException $e) {
            if ($this->flagRejectedContactsFromError($e) === 0) {
                throw $e;
            }

            return $this->syncContact();
        }
    }

    private function syncContact(): Contact
    {
        return DB::transaction(function () {
            $this->people->lockForUpdate();

            $contactId = CustomFieldEnum::CONTACT->value;
            $exist = $this->people->get($contactId);

            // Prepare contact data
            $contactEmail = $this->prepareEmails($this->people, ! $exist);
            $contactPhone = $this->preparePhones($this->people, ! $exist);
            $contactAddress = $this->prepareAddresses($this->people);

            if (! $exist) {
                // Create new contact
                $contact = [
                    'ContactInformation' => [
                        'FirstName' => Str::of($this->people->firstname)->trim(),
                        'LastName' => Str::of($this->people->lastname)->trim(),
                        'MiddleName' => Str::of($this->people->middlename)->trim(),
                        'Emails' => $contactEmail,
                        'Phones' => $contactPhone,
                        'Addresses' => $contactAddress,
                        ...$this->customerWideOptOuts($this->people),
                    ],
                    'LeadInformation' => [
                        'CurrentSalesRepUserId' => $this->vinCredential->user->id ?? 0,
                        'SplitSalesRepUserId' => 0,
                        'LeadSourceId' => 0,
                        'LeadTypeId' => 0,
                        'OnShowRoom' => false,
                        'SaleNotes' => '',
                    ],
                ];

                $contact = Contact::create(
                    $this->vinCredential->dealer,
                    $this->vinCredential->user,
                    $contact
                );

                $this->people->set(
                    $contactId,
                    $contact->id
                );

                // A create does not take text opt-outs, so those need an update too.
                if (empty($contact->information) || $this->phonesOptedOut($this->people)->isNotEmpty()) {
                    $contact = $this->updateContact(
                        $contactEmail,
                        $contactPhone,
                        $contactAddress,
                        $this->people
                    );
                }
            } else {
                // Update existing contact
                $contact = $this->updateContact(
                    $contactEmail,
                    $contactPhone,
                    $contactAddress,
                    $this->people
                );
            }

            return $contact;
        });
    }

    /**
     * Prepare emails for contact. Skips addresses already flagged undeliverable
     * (hard bounce / invalid) so we never re-push one VinSolutions has rejected.
     */
    protected function prepareEmails(People $people, bool $isNew): array
    {
        $emails = $people->getEmails()->filter(
            fn (CustomerContact $email): bool => $email->isDeliverable()
        );
        $contactEmail = [];

        $i = 1;
        foreach ($emails as $email) {
            $contactEmail[] = [
                'EmailId' => $isNew ? 0 : $i,
                'EmailAddress' => strtolower(trim((string) $email->value)),
                'EmailType' => 'primary',
            ];
            $i++;
        }

        return $contactEmail;
    }

    /**
     * VinSolutions returns a 400 (System.ArgumentException) when it can't verify an address or phone
     * — stricter than what we can validate locally. Parse the rejected value out of the response,
     * mark the matching contact INVALID (prepare{Emails,Phones} then stop sending it), and report how
     * many we flagged so the caller knows whether a retry is worth it. Returns 0 for any other error
     * so genuine failures still surface to Sentry.
     */
    protected function flagRejectedContactsFromError(ClientException $e): int
    {
        $response = $e->getResponse();
        if ($response === null) {
            return 0;
        }

        $body = (string) $response->getBody();

        return $this->flagRejectedEmails($body) + $this->flagRejectedPhones($body);
    }

    /** "<email> is not valid" — flag the matching email contact. */
    private function flagRejectedEmails(string $body): int
    {
        if (! str_contains($body, 'is not valid')) {
            return 0;
        }

        preg_match_all('/[\w.+-]+@[\w-]+\.[\w.-]+/', $body, $matches);
        $rejected = array_map('strtolower', $matches[0] ?? []);
        if ($rejected === []) {
            return 0;
        }

        $flagged = 0;
        foreach ($this->people->getEmails() as $email) {
            $value = strtolower(trim((string) $email->value));
            if (in_array($value, $rejected, true) && ! $email->validation_status->isPermanentFailure()) {
                $email->markInvalid();
                $flagged++;
            }
        }

        return $flagged;
    }

    /**
     * "Not a valid Phone Number: <digits>" — match on the exact digits we submitted (country code
     * stripped, same transform as preparePhones) and flag that phone contact INVALID.
     */
    private function flagRejectedPhones(string $body): int
    {
        preg_match_all('/Not a valid Phone Number:\s*(\d+)/', $body, $matches);
        $rejected = $matches[1] ?? [];
        if ($rejected === []) {
            return 0;
        }

        $flagged = 0;
        foreach ($this->people->getPhones()->merge($this->people->getCellPhones()) as $phone) {
            $submitted = Phone::removeUSCountryCode($phone->getCleanPhone());
            if (in_array($submitted, $rejected, true) && ! $phone->validation_status->isPermanentFailure()) {
                $phone->markInvalid();
                $flagged++;
            }
        }

        return $flagged;
    }

    /**
     * Prepare phones for contact. Skips numbers already flagged undeliverable (hard bounce /
     * invalid) so we never re-push one VinSolutions has rejected.
     */
    protected function preparePhones(People $people, bool $isNew): array
    {
        $contactPhone = [];

        $i = 1;
        foreach ($people->getPhones()->merge($people->getCellPhones()) as $phone) {
            if (! $phone->isDeliverable()) {
                continue;
            }
            $contactPhone[] = [
                'PhoneId' => $isNew ? 0 : $i,
                'Number' => Phone::removeUSCountryCode($phone->getCleanPhone()),
                'PhoneType' => 'Cell',
            ];
            $i++;
        }

        return $contactPhone;
    }

    /**
     * Every address leaves here as AddressId 0 ("new"). On an update, alignAddressIds() swaps in
     * the id VinSolutions already holds for that address type; a made-up id (1, 2, ...) points at a
     * record the contact does not have and VinSolutions drops the address without an error.
     */
    protected function prepareAddresses(People $people): array
    {
        return $people->address()
            ->latest('created_at')
            ->get()
            ->map(fn (PeopleAddress $address): array => new Address(0, $address)->transform())
            ->all();
    }

    protected function alignAddressIds(array $addresses, array $existing): array
    {
        $existingIdsByType = [];
        foreach ($existing as $vinAddress) {
            $type = $vinAddress['AddressType'] ?? null;
            if ($type !== null && ! isset($existingIdsByType[$type]) && ! empty($vinAddress['AddressId'])) {
                $existingIdsByType[$type] = (int) $vinAddress['AddressId'];
            }
        }

        foreach ($addresses as &$address) {
            $address['AddressId'] = $existingIdsByType[$address['AddressType']] ?? 0;
            unset($existingIdsByType[$address['AddressType']]);
        }
        unset($address);

        return $addresses;
    }

    protected function processDriversLicense(People $people): ?array
    {
        $license = $people->getDriverLicense();

        if ($license === null) {
            return null;
        }

        return [
            'State' => $license->state,
            'Name' => $license->firstname ?? $people->firstname,
            'LastName' => $license->lastname ?? $people->lastname,
            'PostalCode' => $this->resolveLicenseZipCode($people, $license),
            'Country' => 'USA',
            'LicenseID' => $license->number,
            'DateOfBirth' => $license->dob?->format(self::VIN_SOLUTION_DATE_FORMAT),
            'ExpirationDate' => $license->expirationDate?->format(self::VIN_SOLUTION_DATE_FORMAT),
            'IssueDate' => null,
            'Sex' => null,
        ];
    }

    protected function resolveLicenseZipCode(People $people, DriverLicense $license): ?string
    {
        if ($license->address !== null && preg_match('/\b\d{5}(-\d{4})?\b/', $license->address, $matches)) {
            return $matches[0];
        }

        return $people->getDefaultAddress()?->zip;
    }

    /**
     * A stopped number is a text opt-out on that number, unless a rep opted it back in there: then it is
     * reopened here instead. The customer-wide flags are only ever set here, never cleared: the dealer may
     * be the one who set them.
     */
    protected function applyOptOuts(Contact $contact, People $people): void
    {
        $consent = new ConsentSyncService($people);

        foreach ($people->getAllPhones() as $phone) {
            $number = (string) $phone->value;

            if ($consent->textsReopenedHere($contact, $number)) {
                $contact->optInToTexts($number);

                continue;
            }

            if (! $phone->isOptedOut()) {
                // Opted out there since our last read. Closed here too, or it would later read as reopened here.
                if ($contact->hasOptedOutOfTexts($number)) {
                    $phone->opOut();
                }

                continue;
            }

            if (! $consent->textsReopenedInCrm($contact, $number)) {
                $contact->optOutOfTexts($number);

                continue;
            }

            if (! $contact->isDoNotCall()) {
                $people->optInAddress($number, CustomerContact::PHONE_TYPES);
            }
        }

        if ($consent->emailReopenedInCrm($contact)) {
            // Only the emails it lists: the flag says nothing about one it does not have.
            foreach ($contact->information['Emails'] ?? [] as $email) {
                $people->optInAddress((string) ($email['EmailAddress'] ?? ''), CustomerContact::EMAIL_TYPES);
            }
        }

        $contact->information = [
            ...$contact->information,
            ...array_filter($this->customerWideOptOuts($people)),
        ];
    }

    /**
     * VinSolutions keeps these for the whole customer and a pull closes every address under them, so one
     * stopped address is not enough to set either.
     *
     * @return array{DoNotCall: bool, DoNotEmail: bool}
     */
    private function customerWideOptOuts(People $people): array
    {
        $doNotContact = ConsentGuard::isDoNotContact($people);
        $emails = $people->getEmails();

        return [
            'DoNotCall' => $doNotContact,
            'DoNotEmail' => $doNotContact
                || ($emails->isNotEmpty() && $emails->every(fn (CustomerContact $email): bool => $email->isOptedOut())),
        ];
    }

    /**
     * @return Collection<int, CustomerContact>
     */
    private function phonesOptedOut(People $people): Collection
    {
        return $people->getAllPhones()->filter(fn (CustomerContact $phone): bool => $phone->isOptedOut());
    }

    /**
     * Update Contact.
     */
    protected function updateContact(
        array $emails,
        array $phone,
        array $address,
        People $people
    ): Contact {
        $vinContactService = new ContactService(
            $this->vinCredential,
        );
        $contact = $vinContactService->getContactByPeople($people);

        // Update basic information
        $contact->information['FirstName'] = $this->people->firstname;
        $contact->information['LastName'] = $this->people->lastname;
        $contact->emails = $emails;
        $contact->phones = $phone;

        $seenBefore = new ConsentSyncService($people)->seen($contact);
        $this->applyOptOuts($contact, $people);
        $consentPushed = new ConsentSyncService($people)->seen($contact) !== $seenBefore;

        if (! empty($address)) {
            $contact->addresses = $this->alignAddressIds($address, $contact->addresses);
        }

        $licenseData = $this->processDriversLicense($people);
        if ($licenseData) {
            $contact->licenseData = $licenseData;
        }

        // Process credit app info
        $creditAppInfo = $people->get(PeopleCustomFieldEnum::CREDIT_APP->value);
        if ($creditAppInfo && isset($creditAppInfo['personalInformation']) && ! empty($creditAppInfo['personalInformation'])) {
            // Avoid overwriting the credit app info if we have it
            $contact->personalInformation = $creditAppInfo['personalInformation'];
        }

        $updated = $contact->update($this->vinCredential->dealer, $this->vinCredential->user);

        // Read back, never assumed: an opt-out VinSolutions did not take would later read as a rep's opt-in.
        $consentPushed
            ? rescue(fn () => $this->rememberConsent(
                $people,
                $contact,
                $vinContactService->getContactByPeople($people)
            ))
            : $this->rememberConsent($people, $contact, $contact);

        return $updated;
    }

    private function rememberConsent(People $people, Contact $pushed, Contact $stored): void
    {
        $people->set(
            CustomFieldEnum::CONSENT_LAST_SEEN->value,
            new ConsentSyncService($people)->confirmed($pushed, $stored)
        );
    }
}
