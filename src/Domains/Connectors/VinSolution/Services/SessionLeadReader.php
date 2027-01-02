<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\DataTransferObject\SessionLead;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\SmsSubscriberStatusEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ApiPausedException;
use Kanvas\Connectors\VinSolution\Exceptions\ContactNotFoundException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Leads\LeadDetailClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;

/**
 * Reads a lead through the dealer's own VinConnect session, for when the API is paused.
 */
class SessionLeadReader
{
    // The cell comes first: the first phone is the customer's main one.
    private const array PHONE_TYPES = ['Cell', 'Home', 'Work'];

    private const array TEAM = [
        'Sales Rep' => ['salesRepUserId', 'salesRepName'],
        'BD Agent' => ['bdAgentUserId', 'bdAgentName'],
        'Manager' => ['managerUserId', 'managerName'],
    ];

    public function __construct(
        protected AppInterface $app,
        protected Companies $company,
        protected ?LeadDetailClient $client = null,
        protected ?SessionTokenService $session = null,
    ) {
    }

    public function read(int $vinLeadId): ?SessionLead
    {
        $dealerId = (int) $this->company->get(ConfigurationEnum::COMPANY->value);

        if (! SessionTokenService::isStored($this->company)) {
            throw ApiPausedException::forDealer($dealerId);
        }

        $client = $this->client ?? new LeadDetailClient();
        $session = $this->session ?? new SessionTokenService($this->app, $this->company);

        $detail = $session->withAccessToken(fn (string $token): ?array => $client->lead($token, $vinLeadId));

        if ($detail === null) {
            return null;
        }

        // One login can see several dealers, and a lead is found by its id whichever one it belongs to.
        if ((int) ($detail['dealerId'] ?? 0) !== $dealerId) {
            throw new VinSolutionException("VinSolutions lead {$vinLeadId} does not belong to dealer {$dealerId}");
        }

        $customerId = (int) ($detail['customerId'] ?? 0);
        $customer = $session->withAccessToken(
            fn (string $token): ?array => $client->customer($token, $customerId, $dealerId)
        );
        $preferences = $session->withAccessToken(
            fn (string $token): ?array => $client->preferences($token, $customerId, $dealerId)
        );

        // Without the preferences a customer who opted out would be saved as one who did not.
        if ($customer === null || $preferences === null) {
            throw new ContactNotFoundException("VinSolutions contact {$customerId} not found for this dealer");
        }

        return new SessionLead(
            lead: $this->leadRow($vinLeadId, $customerId, $detail),
            contact: $this->contact($customerId, $customer, $preferences, $detail),
        );
    }

    private function leadRow(int $vinLeadId, int $customerId, array $detail): array
    {
        return [
            'LeadId' => $vinLeadId,
            'CustomerId' => $customerId,
            'CreatedUtc' => $this->createdUtc($detail['createdUtc'] ?? null),
            'LeadStatusType' => (string) ($detail['leadStatusTypeName'] ?? 'Active'),
            'LeadType' => $detail['leadTypeId'] ?? null,
            'newLeadType' => Str::trimToNull((string) ($detail['leadTypeName'] ?? '')) ?? 'INTERNET',
            'LeadSource' => $detail['leadSourceId'] ?? null,
            'LeadSourceName' => $detail['leadSourceName'] ?? null,
            'IsOnShowroom' => false,
            'GroupCategory' => isset($detail['contacted']) ? ($detail['contacted'] ? 'contacted' : 'waiting') : null,
        ];
    }

    /**
     * Their `createdUtc` has the dealer's offset taken off twice: a lead of 19:59 in Chicago reads
     * 07:59Z of the next day, not 01:59Z.
     */
    private function createdUtc(?string $createdUtc): ?string
    {
        if (empty($createdUtc)) {
            return null;
        }

        $created = Carbon::parse($createdUtc, 'UTC');
        $timezone = $this->company->getTimezoneOrUtc();
        $offsetAt = fn (Carbon $instant): int => $instant->copy()->setTimezone($timezone)->getOffset();

        // Twice: on the day the clocks change, the offset at their time is not the one at the real time.
        $near = $created->copy()->addSeconds($offsetAt($created));

        return $created->addSeconds($offsetAt($near))->toIso8601ZuluString();
    }

    private function contact(
        int $customerId,
        array $customer,
        array $preferences,
        array $detail
    ): Contact {
        $first = trim((string) ($customer['first'] ?? ''));
        $last = trim((string) ($customer['last'] ?? ''));
        $companyName = Str::trimToNull((string) ($customer['company']['name'] ?? ''));

        return new Contact([
            'ContactId' => $customerId,
            'ContactInformation' => [
                'FirstName' => $first === '' && $last === '' ? (string) $companyName : $first,
                'MiddleName' => $customer['middle'] ?? null,
                'LastName' => $last,
                'CompanyName' => $companyName,
                'Emails' => $this->emails($customer['emails'] ?? []),
                'Phones' => $this->phones($customer['phones'] ?? []),
                'Addresses' => $this->addresses($customer['addresses'] ?? []),
                // Not said is not a yes: false would reopen an address that was closed.
                'DoNotEmail' => isset($preferences['doNotEmail']) ? (bool) $preferences['doNotEmail'] : null,
                'DoNotCall' => (bool) ($preferences['doNotCall'] ?? false),
            ],
            'SmsPreferences' => array_map(
                fn (array $phone): array => [
                    'PhoneNumber' => (string) ($phone['number'] ?? ''),
                    'PhoneType' => $phone['type'] ?? null,
                    'SubscriberStatus' => $this->textStatus((string) ($phone['consentStatus'] ?? '')),
                ],
                $preferences['phones'] ?? []
            ),
            'DealerTeam' => $this->dealerTeam($detail),
        ]);
    }

    /**
     * `OptedIn` and `Unknown` are the values seen. Anything that says "out" closes the number.
     */
    private function textStatus(string $consentStatus): ?string
    {
        return match (true) {
            stripos($consentStatus, 'out') !== false => SmsSubscriberStatusEnum::OPTED_OUT->value,
            strcasecmp($consentStatus, 'OptedIn') === 0 => SmsSubscriberStatusEnum::OPTED_IN->value,
            default => null,
        };
    }

    private function emails(array $emails): array
    {
        $rows = [];

        foreach ($emails as $type => $email) {
            if (($address = Str::trimToNull((string) ($email['value'] ?? ''))) !== null) {
                $rows[] = ['EmailAddress' => $address, 'EmailType' => (string) $type];
            }
        }

        return $rows;
    }

    private function phones(array $phones): array
    {
        $rows = [];

        foreach (self::PHONE_TYPES as $type) {
            if (($number = Str::trimToNull((string) ($phones[$type]['value'] ?? ''))) !== null) {
                $rows[] = ['Number' => $number, 'PhoneType' => $type, 'PhoneId' => count($rows) + 1];
            }
        }

        return $rows;
    }

    private function addresses(array $addresses): array
    {
        $rows = [];

        foreach ($addresses as $type => $address) {
            $street = trim(($address['street1'] ?? '') . ' ' . ($address['street2'] ?? ''));

            if ($street === '' && empty($address['city']) && empty($address['postalCode'])) {
                continue;
            }

            $rows[] = [
                'AddressType' => (string) $type,
                'StreetAddress' => $street,
                'City' => $address['city'] ?? null,
                'State' => $address['stateOrProvince'] ?? null,
                'PostalCode' => $address['postalCode'] ?? null,
                'County' => $address['countyOrRegion'] ?? null,
            ];
        }

        return $rows;
    }

    private function dealerTeam(array $detail): array
    {
        $team = [];

        foreach (self::TEAM as $role => [$idKey, $nameKey]) {
            if (! empty($detail[$idKey])) {
                $team[] = [
                    'UserId' => $detail[$idKey],
                    'FullName' => $detail[$nameKey] ?? null,
                    'RoleName' => $role,
                ];
            }
        }

        return $team;
    }
}
