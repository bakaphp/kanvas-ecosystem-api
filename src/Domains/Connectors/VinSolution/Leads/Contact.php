<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Leads;

use Illuminate\Support\Str;
use Kanvas\Connectors\VinSolution\Client;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Enums\SmsSubscriberStatusEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ContactNotFoundException;
use Kanvas\Connectors\VinSolution\Services\CreditAppVerificationService;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact as CustomerContact;
use Kanvas\Guild\Customers\Services\CrmConsentService;

class Contact
{
    public int $id;
    public array $information = [];
    public array $emails = [];
    public array $phones = [];
    public array $customerConsent = [];
    public array $dealerTeam = [];
    public array $smsPreferences = [];
    public array $leadInformation = [];
    public array $personalInformation = [];
    public array $licenseData = [];
    public array $addresses = [];
    private bool $smsPreferencesChanged = false;

    /**
     * Initialize.
     */
    public function __construct(array $data)
    {
        $this->id = $data['ContactId'];
        $this->information = $data['ContactInformation'] ?? [];
        $this->customerConsent = $data['CustomerConsent'] ?? [];
        $this->emails = $this->information['Emails'] ?? [];
        $this->phones = $this->information['Phones'] ?? [];
        $this->smsPreferences = $data['SmsPreferences'] ?? [];
        $this->dealerTeam = $data['DealerTeam'] ?? [];
        $this->leadInformation = $data['leadInformation'] ?? [];
        $this->personalInformation = $data['PersonalInformation'] ?? [];
        $this->addresses = $this->information['Addresses'] ?? $data['Addresses'] ?? [];
        $this->licenseData = $data['LicenseData'] ?? [];
    }

    /**
     * Get all the leads for the given dealer.
     */
    public static function getAll(
        Dealer $dealer,
        User $user,
        string $search,
        array $params = [],
        ?Client $client = null
    ): array {
        $client ??= new Client($dealer->id, $user->id);
        $client->useDigitalShowRoomKey();

        $data = [];
        $data['DealerId'] = $dealer->id;
        $data['UserId'] = $user->id;

        $params = http_build_query($params);

        $response = $client->get(
            '/gateway/v1/contact?dealerId=' . $dealer->id . '&userId=' . $user->id . '&searchText=' . $search . '&' . $params,
        );

        return $response;
    }

    public static function validId(mixed $id): ?int
    {
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    public static function getById(
        Dealer $dealer,
        User $user,
        int $contactId,
        ?Client $client = null,
        array $options = []
    ): Contact {
        if ($contactId < 1) {
            throw new ContactNotFoundException('Invalid VinSolutions contact');
        }

        $client ??= new Client($dealer->id, $user->id);
        $response = $client->get(
            '/gateway/v1/contact/' . $contactId . '?dealerId=' . $dealer->id . '&userId=' . $user->id,
            $options
        );

        return self::fromApiResponse($response, $contactId);
    }

    /**
     * VinSolutions answers with a list, but hands back an empty one — not a 404 — for a contact
     * the dealer can no longer reach (merged, moved to another dealer, or deleted), and
     * occasionally the bare contact object instead of a list.
     */
    public static function fromApiResponse(array $response, int $contactId): self
    {
        $contact = $response[0] ?? $response;

        if (! is_array($contact) || ! isset($contact['ContactId'])) {
            throw new ContactNotFoundException(
                'VinSolutions contact ' . $contactId . ' not found for this dealer'
            );
        }

        return new self($contact);
    }

    /**
     * Create a new contact.
     */
    public static function create(Dealer $dealer, User $user, array $data): self
    {
        $client = new Client($dealer->id, $user->id);
        $data['DealerId'] = $dealer->id;
        $data['UserId'] = $user->id;

        $data['ContactInformation'] = self::truncateFirstPhone($data['ContactInformation'] ?? []);

        if (isset($data['ContactInformation']['Addresses'])
            && empty($data['ContactInformation']['Addresses'])) {
            unset($data['ContactInformation']['Addresses']);
        }

        if (! isset($data['ContactInformation']['DealerId'])) {
            $data['ContactInformation']['DealerId'] = $data['DealerId'];
        }

        $response = $client->post('/gateway/v1/contact', json_encode($data));

        return new self($response);
    }

    /**
     * Create a new contact.
     */
    public function update(
        Dealer $dealer,
        User $user,
        ?CreditAppVerificationService $verification = null,
        ?Client $client = null
    ): self {
        if ($this->id < 1) {
            throw new ContactNotFoundException('Invalid VinSolutions contact');
        }

        $client ??= new Client($dealer->id, $user->id);

        $data = $this->buildUpdatePayload($dealer->id, $user->id);

        $response = $client->put(
            '/gateway/v1/contact/' . $this->id,
            json_encode($data, JSON_THROW_ON_ERROR),
            $verification ? ['vin_no_retry' => true, 'allow_redirects' => false] : []
        );

        $data['ContactId'] = $this->id;

        $submitted = new self($data);
        $verification?->verify(
            $submitted,
            $response,
            fn () => self::getById(
                $dealer,
                $user,
                $this->id,
                $client,
                ['timeout' => 5, 'connect_timeout' => 2, 'vin_no_retry' => true, 'allow_redirects' => false]
            )
        );

        return $submitted;
    }

    /**
     * One number can have more than one entry: a single opt-out among them closes it.
     *
     * @return array<int|string, string> status by normalized number
     */
    public function textStatuses(): array
    {
        $statuses = [];

        foreach ($this->smsPreferences as $preference) {
            $number = self::normalizePhone((string) ($preference['PhoneNumber'] ?? ''));
            $status = $preference['SubscriberStatus'] ?? null;

            if ($number === '' || $status === null) {
                continue;
            }

            if (($statuses[$number] ?? null) !== SmsSubscriberStatusEnum::OPTED_OUT->value) {
                $statuses[$number] = $status;
            }
        }

        return $statuses;
    }

    public function textStatus(string $number): ?string
    {
        return $this->textStatuses()[self::normalizePhone($number)] ?? null;
    }

    public function hasOptedOutOfTexts(string $number): bool
    {
        return $this->textStatus($number) === SmsSubscriberStatusEnum::OPTED_OUT->value;
    }

    /**
     * Null while nobody was asked (`Pending`).
     */
    public function isClosedToTexts(string $number): ?bool
    {
        return match ($this->textStatus($number)) {
            SmsSubscriberStatusEnum::OPTED_OUT->value => true,
            SmsSubscriberStatusEnum::OPTED_IN->value => false,
            default => null,
        };
    }

    /**
     * An opt-in under a "do not call" keeps the number closed here, so it is left out and still counts as
     * new once the "do not call" is lifted.
     */
    public function consentMarks(): array
    {
        $entries = [];

        foreach ($this->information['Emails'] ?? [] as $email) {
            $entries[] = [(string) ($email['EmailAddress'] ?? ''), true, $this->information['DoNotEmail'] ?? null];
        }

        foreach (array_keys($this->textStatuses()) as $number) {
            $closed = $this->isClosedToTexts((string) $number);
            $entries[] = [(string) $number, false, $this->isDoNotCall() ? ($closed ?: null) : $closed];
        }

        return CrmConsentService::marks($entries);
    }

    public function isDoNotCall(): bool
    {
        return (bool) ($this->information['DoNotCall'] ?? false);
    }

    public function optOutOfTexts(string $number): void
    {
        $this->setTextStatus($number, SmsSubscriberStatusEnum::OPTED_OUT);
    }

    public function optInToTexts(string $number): void
    {
        $this->setTextStatus($number, SmsSubscriberStatusEnum::OPTED_IN);
    }

    private function setTextStatus(string $number, SmsSubscriberStatusEnum $status): void
    {
        $keys = $this->smsPreferenceKeys($number);

        if ($keys === []) {
            $keys = [count($this->smsPreferences)];
            $this->smsPreferences[] = [
                'PhoneNumber' => self::normalizePhone($number),
                'PhoneType' => 'Cell',
            ];
        }

        foreach ($keys as $key) {
            if (($this->smsPreferences[$key]['SubscriberStatus'] ?? null) === $status->value) {
                continue;
            }

            $this->smsPreferences[$key]['SubscriberStatus'] = $status->value;
            $this->smsPreferencesChanged = true;
        }
    }

    public function buildUpdatePayload(int $dealerId, int $userId): array
    {
        $data = [];
        $data['DealerId'] = $dealerId;
        $data['UserId'] = $userId;

        $cleanedInformation = $this->information;

        // Only the entries that actually changed travel; anything else VinSolutions already has.
        // When nothing changed we drop the key instead of echoing back what VinSolutions gave us —
        // its own stored values may include an address/number its verifier now rejects, and sending
        // those back 400s the PUT on every retry forever.
        $cleanedEmails = $this->changedEntries(
            $this->emails,
            $this->information['Emails'] ?? [],
            'EmailAddress'
        );
        if (! empty($cleanedEmails)) {
            $cleanedInformation['Emails'] = $cleanedEmails;
        } else {
            unset($cleanedInformation['Emails']);
        }

        $cleanedPhones = $this->changedEntries(
            $this->phones,
            $this->information['Phones'] ?? [],
            'Number'
        );
        if (! empty($cleanedPhones)) {
            $cleanedInformation['Phones'] = $cleanedPhones;
        } else {
            unset($cleanedInformation['Phones']);
        }

        $data['ContactInformation'] = $cleanedInformation;

        if (! empty($this->leadInformation)) {
            $data['LeadInformation'] = $this->leadInformation;
        }

        if (! empty($this->licenseData)) {
            $data['LicenseData'] = $this->licenseData;
        }

        if (! empty($this->personalInformation)) {
            $data['PersonalInformation'] = $this->personalInformation;
        }

        // The whole list, so no other number's preference is dropped from the contact.
        if ($this->smsPreferencesChanged) {
            $data['SmsPreferences'] = $this->smsPreferences;
        }

        if (! empty($this->addresses)) {
            $cleanedAddresses = [];
            foreach ($this->addresses as $key => $address) {
                if (! ($address['State'] !== null && empty(trim($address['State'])))) {
                    $cleanedAddresses[$key] = $address;
                }
            }

            if (! empty($cleanedAddresses)) {
                $data['ContactInformation']['Addresses'] = $cleanedAddresses;
            }
        }

        $data['ContactInformation'] = self::truncateFirstPhone($data['ContactInformation']);

        return $data;
    }

    /**
     * VinSolutions takes a 10-digit national number on the first phone slot.
     */
    private static function truncateFirstPhone(array $information): array
    {
        if (isset($information['Phones'][0]['Number'])) {
            $information['Phones'][0]['Number'] = Str::limit(
                preg_replace('/[^0-9]/', '', (string) $information['Phones'][0]['Number']),
                10,
                ''
            );
        }

        return $information;
    }

    private function changedEntries(array $submitted, array $current, string $field): array
    {
        $changed = [];

        foreach ($submitted as $key => $entry) {
            if (isset($entry[$field], $current[$key][$field])
                && $current[$key][$field] !== $entry[$field]) {
                $changed[$key] = $entry;
            }
        }

        return $changed;
    }

    /**
     * The preferences are per phone entry, so one number can have more than one.
     *
     * @return list<int>
     */
    private function smsPreferenceKeys(string $number): array
    {
        $normalized = self::normalizePhone($number);

        return array_keys(array_filter(
            $this->smsPreferences,
            fn (array $preference): bool => $normalized
                === self::normalizePhone((string) ($preference['PhoneNumber'] ?? ''))
        ));
    }

    private static function normalizePhone(string $number): string
    {
        return CustomerContact::normalizeValue($number, ContactTypeEnum::CELLPHONE->value);
    }
}
