<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Zoho\Services;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Arr;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Kanvas\Connectors\Zoho\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Models\Address;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;

final class ZohoFieldMapService
{
    /**
     * Zoho field each person attribute lives in unless the company's map (lead or deal) overrides
     * the Kanvas key. Read on the pull and written on the push, so both directions agree.
     */
    public const array PERSON_FIELDS = [
        'first_name' => 'First_Name',
        'last_name' => 'Last_Name',
        'email' => 'Email',
        'phone' => 'Phone',
        'mobile' => 'Mobile',
        'street' => 'Street',
        'city' => 'City',
        'state' => 'State',
        'zip' => 'Zip_Code',
        'Date_of_Birth' => 'Date_of_Birth',
    ];

    /**
     * Street field names, Kanvas or Zoho, lowercased with separators stripped: `Mailing_Street` and
     * `address_1` land here as `mailingstreet` and `address1`.
     */
    private const array STREET_FIELDS = ['street', 'address', 'address1', 'mailingstreet', 'billingstreet'];

    private const array CREDIT_SCORES = [
        1 => '720-950',
        'Excellent' => 'Excellent(720+)',
        2 => '680-719',
        'Great' => 'Great(680-719)',
        3 => '640-679',
        'Good' => 'Good(650-679)',
        4 => '639 or less',
        'Fair' => 'Fair(600-649)',
        'Poor' => 'Poor(Below 600)',
        'A+' => 'A+',
    ];

    /**
     * Turns `kanvasKey => zohoKey` (or `kanvasKey => ['name' => zohoKey, 'type' => phpType]`) plus an
     * entity's values into a Zoho payload. Numbers and dates go through the caster because
     * settype('$50,000', 'double') is 0.0 and Carbon::parse(null) is today — both send Zoho a value
     * that is wrong rather than absent; the caster yields null instead and the field is skipped.
     * Map keys find the entity's field ignoring case: `Nerdwallet_ID` reads `nerdwallet_id`.
     */
    public static function map(array $map, array $entity): array
    {
        $data = [];

        foreach ($map as $key => $name) {
            $entityKey = Arr::keyIgnoringCase($entity, (string) $key);
            $value = $entityKey !== null ? $entity[$entityKey] : null;

            if (is_array($name)) {
                $type = (string) $name['type'];

                $value = $type === 'date' || ZohoFieldTypeService::isNumericType($type)
                    ? ZohoFieldTypeService::cast($value, $type)
                    : self::castScalar($value, $type);

                $name = $name['name'];
            }

            if (strtolower((string) $key) === 'credit_score' && $value != null) {
                $value = self::CREDIT_SCORES[(int) $value] ?? $value;
            }

            if (strtolower((string) $key) === 'subid' && $value != null) {
                $value = (string) $value;
            }

            if ($value !== null) {
                $data[$name] = $value;
            }
        }

        return $data;
    }

    /**
     * The pull direction of the same map: Zoho record values keyed by the Kanvas custom field they
     * belong to. Mirrors the lead pull exactly — table columns are never written as custom fields,
     * empty Zoho values are left alone rather than wiping what Kanvas has, and `date` entries are
     * normalised to Y-m-d.
     *
     * @param array<string, string|array> $map kanvasKey => zohoKey | ['name' => zohoKey, 'type' => ...]
     * @param array<string, mixed> $record the Zoho record as data
     * @param list<string> $reservedKeys Kanvas keys that are table columns, not custom fields
     * @return array<string, mixed>
     */
    public static function extract(array $map, array $record, array $reservedKeys = []): array
    {
        $customFields = [];

        foreach ($map as $kanvasKey => $zohoConfig) {
            if (! is_string($kanvasKey) || in_array($kanvasKey, $reservedKeys, true)) {
                continue;
            }

            $value = $record[self::zohoFieldName($zohoConfig, $kanvasKey)] ?? null;

            if (empty($value) || self::isPlaceholderStreet($kanvasKey, $value)) {
                continue;
            }

            if (is_array($zohoConfig) && ($zohoConfig['type'] ?? null) === 'date') {
                $value = ZohoFieldTypeService::cast($value, 'date') ?? $value;
            }

            $customFields[$kanvasKey] = $value;
        }

        return $customFields;
    }

    /**
     * A map entry is either the Zoho api name or `['name' => ..., 'type' => ...]`; an empty one
     * means the Kanvas key is already the Zoho name.
     */
    public static function zohoFieldName(mixed $config, string $fallback): string
    {
        $name = is_array($config) ? ($config['name'] ?? null) : $config;

        return is_string($name) && $name !== '' ? $name : $fallback;
    }

    public static function phoneIsMobile(CompanyInterface $company): bool
    {
        return (bool) $company->get(CustomFieldEnum::ZOHO_PHONE_IS_MOBILE->value);
    }

    /**
     * @param string $key one of the PERSON_FIELDS keys
     */
    public static function personFieldName(array $map, string $key): string
    {
        return self::zohoFieldName($map[$key] ?? null, self::PERSON_FIELDS[$key]);
    }

    /**
     * The person's address row as Zoho fields. Merge it after the custom-field map so the row wins
     * and the `street`/`city`/`state`/`zip` custom fields only reach Zoho when the person has none.
     *
     * @return array<string, string>
     */
    public static function addressFields(?Address $address, array $map): array
    {
        $fields = [];

        foreach (self::addressValues($address) as $key => $value) {
            $fields[self::personFieldName($map, $key)] = $value;
        }

        return $fields;
    }

    /**
     * The address row as the four person keys, both street lines in one, empties dropped.
     *
     * @return array<string, string>
     */
    public static function addressValues(?Address $address): array
    {
        if ($address === null) {
            return [];
        }

        $values = [
            'street' => trim((string) $address->address . ' ' . (string) $address->address_2),
            'city' => $address->city,
            'state' => $address->state,
            'zip' => $address->zip,
        ];

        if (Str::isPlaceholderAddress($values['street'])) {
            unset($values['street']);
        }

        return array_filter(array_map(fn ($value) => Str::trimToNull((string) $value), $values));
    }

    public static function isPlaceholderStreet(string $field, mixed $value): bool
    {
        return is_string($value) && self::isStreetField($field) && Str::isPlaceholderAddress($value);
    }

    private static function isStreetField(string $field): bool
    {
        return in_array(strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $field)), self::STREET_FIELDS, true);
    }

    /**
     * @return list<string>
     */
    public static function tableColumns(Model $model): array
    {
        $connectionName = $model->getConnection()->getName();
        $table = $model->getTable();

        return Cache::remember(
            "zoho_table_columns_{$connectionName}_{$table}",
            3600,
            fn () => Schema::connection($connectionName)->getColumnListing($table)
        );
    }

    public static function leadMapFor(CompanyInterface $company): array
    {
        $map = $company->get(CustomFieldEnum::FIELDS_MAP->value);

        return is_array($map) ? $map : [];
    }

    /**
     * The company's ZOHO_DEAL_FIELDS_MAP or the default. Same shape as the lead map, Kanvas-first:
     * `kanvasKey => zohoKey` or `kanvasKey => ['name' => zohoKey, 'type' => phpType]`.
     */
    public static function dealMapFor(CompanyInterface $company): array
    {
        $map = $company->get(CustomFieldEnum::ZOHO_DEAL_FIELDS_MAP->value);

        return is_array($map) && $map !== [] ? $map : self::defaultDealMap();
    }

    /**
     * @return array<string, string> kanvasKey => zohoKey
     */
    public static function defaultDealMap(): array
    {
        return [
            'business_legal_name' => 'Business_Name',
            'business_dba' => 'DBA',
            'business_ein' => 'EIN',
            'business_stated_monthly_revenue' => 'Monthly_Business_Revenue',
            'funding_estimated_annual_revenue' => 'Annual_Revenue',
            'funding_amount_requested' => 'Amount_Requested',
            'business_start_date' => 'Business_Start_Date',
            'business_address_line' => 'Employer_Address',
            'business_city' => 'City',
            'business_state' => 'State',
            'business_zip' => 'Zip_Code',
        ];
    }

    /**
     * @return array<string, string> Zoho field => URL
     */
    public static function leadIdLinkFields(Lead $lead, ?string $zohoLeadId): array
    {
        return self::recordLinkFields($lead, CustomFieldEnum::ZOHO_LEAD_ID_LINK_FIELDS, 'lead', $zohoLeadId);
    }

    /**
     * @return array<string, string> Zoho field => URL
     */
    public static function dealIdLinkFields(Deal $deal, ?string $zohoDealId): array
    {
        return self::recordLinkFields($deal, CustomFieldEnum::ZOHO_DEAL_ID_LINK_FIELDS, 'deal', $zohoDealId);
    }

    /**
     * The company's link map resolved for one record. Templates may use {zoho_<kind>_id}, {<kind>_id}
     * and {<kind>_uuid}; an entry whose template is not a string is dropped.
     *
     * @return array<string, string>
     */
    private static function recordLinkFields(
        Lead|Deal $record,
        CustomFieldEnum $setting,
        string $kind,
        ?string $zohoId
    ): array {
        $templates = $record->company->get($setting->value);

        if (! is_array($templates) || empty($zohoId)) {
            return [];
        }

        $placeholders = [
            '{zoho_' . $kind . '_id}' => $zohoId,
            '{' . $kind . '_id}' => (string) $record->getId(),
            '{' . $kind . '_uuid}' => (string) $record->uuid,
        ];

        $links = [];

        foreach ($templates as $zohoField => $template) {
            if (! is_string($zohoField) || $zohoField === '' || ! is_string($template)) {
                continue;
            }

            $links[$zohoField] = strtr($template, $placeholders);
        }

        return $links;
    }

    private static function castScalar(mixed $value, string $type): mixed
    {
        settype($value, $type);

        return $value;
    }
}
