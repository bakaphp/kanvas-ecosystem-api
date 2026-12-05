<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm\DataTransferObject;

use Baka\Support\DateHelper;
use Baka\Support\Number;
use Baka\Support\Str;
use Kanvas\Guild\Leads\Models\Lead;
use Override;
use Spatie\LaravelData\Data;

/**
 * The submission Boosted CRM's webhook turns into a Zoho Enquiries record. Property names are
 * their field names. The person, contacts and address come from the lead's People; the rest are
 * the form's own answers, read from the lead's custom fields.
 */
class Enquiry extends Data
{
    public function __construct(
        public ?string $Name = null,
        public ?string $First_Name = null,
        public ?string $Last_Name = null,
        public ?string $Email_Address = null,
        public ?string $Phone_Number = null,
        public ?string $Company_Name = null,
        public ?string $Source = null,
        public ?string $Lead_Source = null,
        public int|float|null $Amount_Requested = null,
        public int|float|null $Verifiable_Income = null,
        public ?string $Credit_Score = null,
        public ?string $Date_Of_Birth = null,
        public ?bool $Credit_Pull_Approved = null,
        public ?bool $I_understand = null,
        public ?bool $Do_you_have_a_co_applicant1 = null,
        public ?string $Address_1_Street_Address = null,
        public ?string $Address_1_City = null,
        public ?string $Address_1_State_Province = null,
        public ?string $Address_1_Zip_Postal_Code = null,
        public ?string $Address_1_Country_Region = null,
        public ?string $IP_Address = null,
        public ?string $SubID = null,
        public ?string $Zoho_Forms = null,
    ) {
    }

    public static function fromLead(Lead $lead): self
    {
        $people = $lead->people;
        $address = $people?->getDefaultAddress();
        $form = self::formValues($lead->getAll());
        $street = $address?->streetLine();

        return new self(
            Name: Str::trimToNull($people?->getName()) ?? self::text($form, 'Name'),
            First_Name: Str::trimToNull($people?->firstname) ?? self::text($form, 'First_Name'),
            Last_Name: Str::trimToNull($people?->lastname) ?? self::text($form, 'Last_Name'),
            Email_Address: $people?->getEmails()->first()?->value ?? self::text($form, 'Email_Address', 'Email'),
            Phone_Number: $people?->getAllPhones()->first()?->value ?? self::text($form, 'Phone_Number', 'Phone'),
            Company_Name: self::text($form, 'Company_Name', 'Company')
                ?? Str::trimToNull($lead->organization?->name),
            Source: self::text($form, 'Source'),
            Lead_Source: self::text($form, 'Lead_Source'),
            Amount_Requested: self::number($form, 'Amount_Requested'),
            Verifiable_Income: self::number($form, 'Verifiable_Income'),
            Credit_Score: self::text($form, 'Credit_Score'),
            Date_Of_Birth: self::date($form, 'Date_Of_Birth'),
            Credit_Pull_Approved: self::boolean($form, 'Credit_Pull_Approved'),
            I_understand: self::boolean($form, 'I_understand'),
            Do_you_have_a_co_applicant1: self::boolean($form, 'Do_you_have_a_co_applicant1'),
            Address_1_Street_Address: (Str::isPlaceholderAddress($street) ? null : $street)
                ?? self::text($form, 'Address_1_Street_Address'),
            Address_1_City: Str::trimToNull($address?->city)
                ?? self::text($form, 'Address_1_City'),
            Address_1_State_Province: Str::trimToNull($address?->state)
                ?? self::text($form, 'Address_1_State_Province'),
            Address_1_Zip_Postal_Code: Str::trimToNull($address?->zip)
                ?? self::text($form, 'Address_1_Zip_Postal_Code'),
            Address_1_Country_Region: Str::trimToNull($address?->country?->name)
                ?? self::text($form, 'Address_1_Country_Region'),
            IP_Address: self::text($form, 'IP_Address'),
            SubID: self::text($form, 'SubID'),
            Zoho_Forms: self::text($form, 'Zoho_Forms'),
        );
    }

    /**
     * An empty field is left out rather than sent as null, so it never blanks a value on their side.
     * A `false` answer is an answer and is sent.
     */
    #[Override]
    public function toArray(): array
    {
        return array_filter(parent::toArray(), fn (mixed $value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function formValues(array $customFields): array
    {
        $values = [];

        foreach ($customFields as $key => $value) {
            $values[Str::alphanumericLower((string) $key)] ??= $value;
        }

        return $values;
    }

    private static function value(array $form, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = $form[Str::alphanumericLower($key)] ?? null;

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private static function text(array $form, string ...$keys): ?string
    {
        $value = self::value($form, ...$keys);

        return is_scalar($value) ? Str::trimToNull((string) $value) : null;
    }

    private static function number(array $form, string $key): int|float|null
    {
        $value = self::text($form, $key);
        $number = $value === null ? null : Number::toFloat(str_replace('$', '', $value));

        if ($number === null) {
            return null;
        }

        return floor($number) === $number ? (int) $number : $number;
    }

    private static function boolean(array $form, string $key): ?bool
    {
        $value = self::value($form, $key);

        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    private static function date(array $form, string $key): ?string
    {
        $value = self::text($form, $key);

        return $value === null ? null : DateHelper::normalizeDate($value);
    }
}
