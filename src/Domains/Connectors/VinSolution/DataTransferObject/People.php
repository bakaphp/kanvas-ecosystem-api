<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Services\ConsentSyncService;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDTO;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People as ModelsPeople;
use Kanvas\Locations\Models\Countries;

class People extends PeopleDTO
{
    public static function fromContact(
        Contact $customer,
        AppInterface $app,
        Companies $company,
        UserInterface $user
    ): self {
        $country = Countries::getByCode('US');

        $middleName = isset($customer->information['MiddleName']) && ! empty($customer->information['MiddleName']) ? ' ' . $customer->information['MiddleName'] . ' ' : ' ';
        $name = $customer->information['FirstName'] . $middleName . $customer->information['LastName'];

        /** @var ModelsPeople|null $people */
        $people = ModelsPeople::getByCustomFieldTransactionSafe(
            CustomFieldEnum::CONTACT->value,
            (string) $customer->id,
            $company
        );
        $consent = new ConsentSyncService($people);

        // Null, not 0, when the CRM flags nothing: a 0 would reopen an address the customer stopped here.
        $doNotEmail = match (true) {
            (bool) ($customer->information['DoNotEmail'] ?? false) => 1,
            $consent->emailReopenedInCrm($customer) => 0,
            default => null,
        };

        return self::from([
            'app' => $app,
            'company' => $company,
            'user' => $user,
            'firstname' => $customer->information['FirstName'],
            'lastname' => $customer->information['LastName'],
            'name' => $name,
            'middlename' => $middleName,
            //'dob' => $customer->birthday ?? null,
            'contacts' => array_merge(
                array_map(
                    fn ($email) => [
                        'value' => $email['EmailAddress'],
                        'contacts_types_id' => ContactTypeEnum::EMAIL->value,
                        'weight' => $email['EmailType'] === 'Primary' ? 100 : 0,
                        'is_opt_out' => $doNotEmail,
                    ],
                    $customer->emails
                ),
                array_map(
                    fn ($phone) => [
                        'value' => $phone['Number'],
                        'contacts_types_id' => strtolower($phone['PhoneType']) === 'cell' ? ContactTypeEnum::CELLPHONE->value : ContactTypeEnum::PHONE->value,
                        'weight' => (int) $phone['PhoneId'] === 1 ? 100 : $phone['PhoneId'],
                        'is_opt_out' => self::phoneOptOut($customer, $consent, (string) $phone['Number']),
                    ],
                    $customer->phones
                )
            ),
            'address' =>
                array_map(
                    fn ($address) => [
                        'address' => $address['StreetAddress'] ?? ' ',
                        'city' => $address['City'] ?? ' ',
                        'state' => $address['State'] ?? ' ',
                        'zip' => $address['PostalCode'] ?? ' ',
                        'county' => $address['County'] ?? ' ',
                        'country' => $country->name,
                        'country_id' => $country->id,
                        'is_default' => $address['AddressType'] === 'Primary',
                    ],
                    $customer->information['Addresses'] ?? []
                ),
            'branch' => $company->defaultBranch,
            'custom_fields' => [
                CustomFieldEnum::CONTACT->value => $customer->id,
                CustomFieldEnum::CONSENT_LAST_SEEN->value => $consent->seen($customer),
            ],
            'flushPreviousAddress' => true,
        ]);
    }

    /**
     * One opt-out per phone here covers calls and texts, so either one there sets it.
     */
    private static function phoneOptOut(Contact $customer, ConsentSyncService $consent, string $number): ?int
    {
        return match (true) {
            $customer->isDoNotCall() => 1,
            $consent->textsReopenedInCrm($customer, $number) => 0,
            // Opted in here and not pushed yet.
            $consent->textsReopenedHere($customer, $number) => null,
            $customer->hasOptedOutOfTexts($number) => 1,
            default => null,
        };
    }
}
