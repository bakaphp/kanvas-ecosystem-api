<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Support;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Notifications\Interfaces\EmailSignature;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

/**
 * The signature built for a company's email instead of having each person type one. Every company
 * has one, from its own name, address, phone and website. A company with several lots says more in
 * the setting `email_signature`, a map of lots keyed by tag slug, plus a `default`:
 *
 *   {"default": {"address": "..."}, "toyota": {"name": "...", "address": "...", "phone": "...", "website": "..."}}
 *
 * The lot is the first tag slug the map knows; a value it lacks falls to `default`, then to a
 * top-level value of the map, then to the company's own fields. With no lot matched and no phone or
 * website on `default`, every lot's is listed. The name, title, photo and sign-off are the signer's.
 * A person who signs their own email shows their own phone instead, and the company's only when
 * they have none; the agents' signer always shows the company's.
 *
 * It is the signature that signs, in this order: the one built from the map, else the one built from
 * the company's own data, and only where the company has neither, the one a person saved for
 * themselves (UserEmailSignature).
 *
 * The clients preview this same signature before sending (`buildSignature` in the SalesAssist apps),
 * so the two must keep resolving it the same way.
 */
final readonly class CompanyEmailSignature implements EmailSignature
{
    /** The company setting holding the map. A user's own `email_signature` is UserEmailSignature's. */
    public const string SETTING = 'email_signature';
    public const string TITLE_SETTING = 'intro';
    public const string SIGNOFF_SETTING = 'email_signoff';

    private const string DEFAULT_ENTRY = 'default';

    /**
     * @param list<string> $phones
     * @param list<string> $websites
     * @param string|null $lot the tag slug the signature was built from, null when it fell to `default`
     */
    public function __construct(
        public string $signoff,
        public string $name,
        public string $title,
        public ?string $photoUrl,
        public string $companyName,
        public string $address,
        public array $phones,
        public array $websites,
        public ?string $lot = null,
    ) {
    }

    /**
     * Whether the company keeps the map. The signature built from it comes first; without it, the one
     * built from the company's own data (hasOwnDataFor).
     */
    public static function isConfiguredFor(Companies $company): bool
    {
        return self::config($company) !== [];
    }

    /**
     * Whether the company has anything of its own to sign with beyond its name: an address, a phone
     * or a website. A company with none of them and no map is the only one where a signature a
     * person saved for themselves is still what signs.
     */
    public static function hasOwnDataFor(Companies $company): bool
    {
        return self::companyAddress($company) !== ''
            || Str::trimmedStringOrNull($company->phone) !== null
            || Str::trimmedStringOrNull($company->website) !== null;
    }

    /**
     * Whether an email that asks for the company's sign-off gets a built one. Where it does not, the
     * caller's own default stands: the template's sign-off, or none.
     */
    public static function signsAgentsOf(Companies $company, Apps $app): bool
    {
        return self::agentSigner($company, $app) !== null;
    }

    /**
     * The company's agents sign as the user who writes their messages (`ai-agent-user-id`), the same
     * way a person signs their own: the persona is a user like any other. Only a member of the
     * company signs: the setting holds a bare user id, and a stranger's name must never close a
     * company's email.
     */
    public static function agentSigner(Companies $company, Apps $app): ?Users
    {
        $userId = $company->get(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value);
        $user = is_numeric($userId) && (int) $userId > 0
            ? Users::query()->notDeleted()->find((int) $userId)
            : null;

        if ($user === null) {
            return null;
        }

        try {
            UsersRepository::belongsToThisApp($user, $app, $company);
        } catch (ModelNotFoundException) {
            return null;
        }

        return $user;
    }

    /**
     * @param list<string> $tagSlugs in the order they decide the lot: the lead's first, then the signer's
     * @param bool $signerPhoneFirst the signer's own phone is the one shown, the company's only when they have none
     */
    public static function for(
        Companies $company,
        ?Users $signer,
        array $tagSlugs = [],
        bool $signerPhoneFirst = false
    ): ?self {
        if ($signer === null) {
            return null;
        }

        $config = self::config($company);

        $lot = array_find(
            $tagSlugs,
            static fn (string $slug): bool => $slug !== self::DEFAULT_ENTRY && is_array($config[$slug] ?? null)
        );
        $sources = [$lot !== null ? $config[$lot] : [], self::entry($config, self::DEFAULT_ENTRY), $config];
        $pick = static fn (string $field): ?string => array_find(
            array_map(
                static fn (array $source): ?string => Str::trimmedStringOrNull($source[$field] ?? null),
                $sources
            ),
            static fn (?string $value): bool => $value !== null
        );

        $signerPhone = $signerPhoneFirst ? Str::trimmedStringOrNull($signer->phone_number) : null;

        return new self(
            signoff: Str::trimmedStringOrNull($signer->get(self::SIGNOFF_SETTING)) ?? self::DEFAULT_SIGNOFF,
            name: $signer->fullName(),
            title: Str::trimmedStringOrNull($signer->get(self::TITLE_SETTING)) ?? '',
            photoUrl: UserEmailSignature::photoUrlOf($signer),
            companyName: $pick('name') ?? Str::trimmedStringOrNull($company->name) ?? '',
            address: $pick('address') ?? self::companyAddress($company),
            phones: array_map(
                self::formatPhone(...),
                $signerPhone !== null
                    ? [$signerPhone]
                    : self::listed(
                        $config,
                        'phone',
                        $pick('phone'),
                        $lot,
                        Str::trimmedStringOrNull($company->phone)
                    )
            ),
            websites: self::listed(
                $config,
                'website',
                $pick('website'),
                $lot,
                Str::trimmedStringOrNull($company->website)
            ),
            lot: $lot
        );
    }

    public function toHtml(): string
    {
        return SignatureHtml::renderPartial('company-signature', [
            'signoff' => $this->signoff,
            'name' => $this->name,
            'title' => $this->title,
            'photo_url' => $this->photoUrl,
            'company_name' => $this->companyName,
            'address_lines' => preg_split('/\R/u', $this->address, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            'phones' => array_map(
                static fn (string $phone): array => [
                    'label' => $phone,
                    'dial' => preg_replace('/[^\d+]/', '', $phone),
                ],
                $this->phones
            ),
            'websites' => array_map(
                static fn (string $website): array => [
                    'url' => preg_match('#^https?://#i', $website) === 1 ? $website : 'https://' . $website,
                    'label' => rtrim((string) preg_replace('#^(https?://)?(www\.)?#i', '', $website), '/'),
                ],
                $this->websites
            ),
        ]);
    }

    public function toText(): string
    {
        return implode("\n", array_filter([
            $this->signoff,
            $this->name,
            $this->title,
            $this->companyName,
            $this->address,
            ...array_map(static fn (string $phone): string => 'Sales: ' . $phone, $this->phones),
            implode(' | ', $this->websites),
        ], static fn (string $line): bool => $line !== ''));
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(Companies $company): array
    {
        return UserEmailSignature::decodeSetting($company->get(self::SETTING)) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(array $config, string $key): array
    {
        return is_array($config[$key] ?? null) ? $config[$key] : [];
    }

    /**
     * The lot's own (or `default`'s), else every lot's when no lot was matched, else the company's.
     *
     * @return list<string>
     */
    private static function listed(
        array $config,
        string $field,
        ?string $own,
        ?string $lot,
        ?string $fromCompany
    ): array {
        if ($own !== null) {
            return [$own];
        }

        if ($lot === null) {
            $everyLot = [];

            foreach ($config as $key => $entry) {
                $value = $key !== self::DEFAULT_ENTRY && is_array($entry)
                    ? Str::trimmedStringOrNull($entry[$field] ?? null)
                    : null;

                if ($value !== null && ! in_array($value, $everyLot, true)) {
                    $everyLot[] = $value;
                }
            }

            if ($everyLot !== []) {
                return $everyLot;
            }
        }

        return $fromCompany !== null ? [$fromCompany] : [];
    }

    /**
     * 999-999-9999 for a US number, with or without a leading 1; anything else as it was typed.
     */
    private static function formatPhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);
        $national = strlen($digits) === 11 && str_starts_with($digits, '1') ? substr($digits, 1) : $digits;

        return strlen($national) === 10
            ? substr($national, 0, 3) . '-' . substr($national, 3, 3) . '-' . substr($national, 6)
            : $phone;
    }

    private static function companyAddress(Companies $company): string
    {
        $joined = static fn (string $glue, ?string ...$parts): string => implode(
            $glue,
            array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== '')
        );
        $text = Str::trimmedStringOrNull(...);
        $street = $joined(' ', $text($company->address), $text($company->address_2));
        $region = $joined(' ', $text($company->state), $text($company->zip));
        $locality = $joined(', ', $text($company->city), $region);

        return $joined("\n", $street, $locality);
    }
}
