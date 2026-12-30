<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\DataTransferObject;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Connectors\Elead\Entities\Customer;
use Kanvas\Connectors\Elead\Entities\Lead as LeadEntity;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\DataTransferObject\People;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\DataTransferObject\Lead as DataTransferObjectLead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Guild\LeadSources\Models\LeadSource;
use Kanvas\Locations\Models\Countries;
use Kanvas\Users\Models\UserConfig;

class Lead extends DataTransferObjectLead
{
    public static function fromLeadEntity(LeadEntity $lead, UserInterface $user): self
    {
        $people = self::peopleFromCustomer($lead->customer(), $user);

        $eLeadOwnerId = null;

        if (isset($lead->salesTeam[0])) {
            $eLeadOwnerId = UserConfig::where('name', CustomFieldEnum::getUserKey($lead->company))
            ->where('value', $lead->salesTeam[0]['id'])
            ->first();
        }

        $source = LeadSource::where('name', $lead->source)
            ->fromApp($lead->app)
            ->fromCompany($lead->company)
            ->first();

        $leadType = LeadType::where('name', $lead->upType)
            ->fromCompany($lead->company)
            ->fromApp($lead->app)
            ->first();

        $status = LeadStatus::findVisibleByName((string) $lead->status, $lead->app, $lead->company);

        $customFields = [
            CustomFieldEnum::OPPORTUNITY_ID->value => $lead->id,
        ];

        if (! empty($lead->subSource)) {
            $customFields['sub_source'] = $lead->subSource;
        }

        return self::from([
            'app' => $lead->app,
            'branch' => $lead->company->defaultBranch,
            'user' => $user,
            'title' => $people->firstname . ' ' . $people->lastname . ' Opp',
            'pipeline_stage_id' => 0,
            'people' => $people,
            'type_id' => $leadType?->id ?? 0,
            'source_id' => $source?->id ?? 0,
            'status_id' => $status?->id ?? 0,
            'leads_owner_id' => $eLeadOwnerId?->user_id ?? 0,
            'custom_fields' => $customFields,
        ]);
    }

    public static function peopleFromCustomer(Customer $customer, UserInterface $user): People
    {
        $firstname = $customer->isBusiness ? $customer->businessName : $customer->firstName;
        $country = Countries::getByCode('US');
        $consent = Customer::consent((string) $customer->id, $customer->company);

        return People::from([
            'app' => $customer->app,
            'company' => $customer->company,
            'user' => $user,
            'firstname' => $firstname,
            'lastname' => $customer->lastName ?? null,
            'dob' => $customer->birthday ?? null,
            'contacts' => array_merge(
                array_map(
                    fn ($email) => [
                        'value' => $email['address'],
                        'contacts_types_id' => ContactTypeEnum::EMAIL->value,
                        'weight' => 0,
                        'is_opt_out' => $consent->optOutToPull($email['address'], true, $email['doNotEmail'] ?? null),
                    ],
                    $customer->emails
                ),
                array_map(
                    fn ($phone) => [
                        'value' => $phone['number'] ?? '',
                        'contacts_types_id' => isset($phone['phoneType']) && strtolower($phone['phoneType']) === 'cellular'
                            ? ContactTypeEnum::CELLPHONE->value
                            : ContactTypeEnum::PHONE->value,
                        'weight' => isset($phone['phoneType']) && ((int)$phone['phoneType'] === 1 || strtolower($phone['phoneType']) === 'cellular')
                            ? 100
                            : 0,
                        'is_opt_out' => $consent->optOutToPull(
                            $phone['number'] ?? '',
                            false,
                            $phone['doNotText'] ?? null
                        ),
                    ],
                    $customer->phones
                )
            ),
            'address' =>
                array_map(
                    fn ($address) => [
                        'address' => $address['addressLine1'] ?? '',
                        'city' => $address['city'] ?? '',
                        'state' => $address['state'] ?? '',
                        'country' => $country->name,
                        'country_id' => $country->id,
                        'zip' => $address['zip'] ?? '',
                    ],
                    $customer->addresses ?? []
                ),
            'branch' => $customer->company->defaultBranch,
            'custom_fields' => [
                CustomFieldEnum::CUSTOMER_ID->value => $customer->id,
                CustomFieldEnum::CONSENT_LAST_READ->value => $consent->withLastRead(
                    Customer::consentMarks($customer->emails, $customer->phones)
                ),
            ],
        ]);
    }
}
