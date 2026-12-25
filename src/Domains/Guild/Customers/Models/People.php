<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Models;

use Baka\Support\Str;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\SoftDeletesTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Kanvas\AdminLinks\Enums\AdminLinkSectionEnum;
use Kanvas\AdminLinks\Traits\HasAdminLink;
use Kanvas\Analytics\Reporting\Observers\ReportSourceObserver;
use Kanvas\Approvals\Traits\HasApprovals;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Event\Events\Concerns\HasEventResources;
use Kanvas\Event\Participants\Models\Participant;
use Kanvas\Event\Programs\Models\ProgramProgress;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Filesystem\Repositories\FilesystemEntitiesRepository;
use Kanvas\Guild\Concerns\HasDefaultChannel;
use Kanvas\Guild\Concerns\HasNotesChannel;
use Kanvas\Guild\Concerns\TracksLastActivity;
use Kanvas\Guild\Customers\DataTransferObject\Address as DataTransferObjectAddress;
use Kanvas\Guild\Customers\DataTransferObject\DriverLicense;
use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Enums\AddressTypeEnum;
use Kanvas\Guild\Customers\Enums\ContactCustomFieldEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Enums\ContactValidationStatusEnum;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Observers\PeopleObserver;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Locations\Models\Countries;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Social\Interactions\Traits\LikableTrait;
use Kanvas\Social\Interactions\Traits\SocialInteractionsTrait;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Templates\Contracts\ExposesTemplateData;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Override;
use Throwable;

/**
 * Class People.
 *
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $users_id
 * @property int $companies_id
 * @property string $name
 * @property string|null $firstname
 * @property string|null $middlename = null
 * @property string|null $lastname
 * @property string|null $license_number
 * @property string|null $license_expiration_date
 * @property string|null $license_state
 * @property string|null $dob = null
 * @property string|null $google_contact_id
 * @property string|null $facebook_contact_id
 * @property string|null $linkedin_contact_id
 * @property string|null $twitter_contact_id
 * @property string|null $instagram_contact_id
 * @property string|null $apple_contact_id
 */
#[ObservedBy([PeopleObserver::class, ReportSourceObserver::class])]
class People extends BaseModel implements ExposesTemplateData
{
    use HasAdminLink;
    use HasApprovals;
    use CanUseWorkflow;
    use CascadeSoftDeletes;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use EmitsLedgerEventsForEntity;
    use HasDefaultChannel;
    use HasEventResources;
    use HasLightHouseCache;
    use HasNotesChannel;
    use HasTagsTrait;
    use LikableTrait;
    use Notifiable;
    use SocialInteractionsTrait;
    use SoftDeletesTrait;
    use TracksLastActivity;
    use UuidTrait;

    public const string DELETED_AT = 'is_deleted';

    protected $table = 'peoples';
    protected $guarded = [];

    protected $cascadeDeletes = ['contacts', 'address'];

    protected $casts = [
        'dob' => 'datetime:Y-m-d',
        'license_expiration_date' => 'datetime:Y-m-d',
        'is_deleted' => 'boolean',
        'first_message_at' => 'datetime',
        'last_message_at' => 'datetime',
    ];

    public function trashed()
    {
        return (bool) $this->{$this->getDeletedAtColumn()};
    }

    /**
     * People is gated explicitly by RequestPeopleApprovalActivity, never by its own lifecycle —
     * same reasoning as Message: a hot table, saved constantly, that would otherwise pay an
     * approval_policies lookup on every save just to learn there is no on-create policy.
     */
    protected static function approvalUsesLifecycleTriggers(): bool
    {
        return false;
    }

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'People';
    }

    #[Override]
    public function adminLinkSection(): AdminLinkSectionEnum
    {
        return AdminLinkSectionEnum::PEOPLE;
    }

    public function address(): HasMany
    {
        return $this->hasMany(
            Address::class,
            'peoples_id',
            'id'
        );
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(
            Contact::class,
            'peoples_id',
            'id'
        );
    }

    public function leads(): HasMany
    {
        return $this->hasMany(
            Lead::class,
            'people_id',
            'id'
        )->notDeleted()
            ->orderBy('created_at', 'desc');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(
            Order::class,
            'peoples_id',
            'id'
        )->orderBy('created_at', 'desc');
    }

    public function peopleType(): BelongsTo
    {
        return $this->belongsTo(PeopleType::class, 'people_types_id');
    }

    public function programProgress(): HasMany
    {
        return $this->hasMany(ProgramProgress::class, 'people_id', 'id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class, 'people_id', 'id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class, 'contact_people_id', 'id');
    }

    /**
     * Structured address shape `{address, address_2, city, state, zip, country}` for the BILLING-typed
     * row in `peoples_address`. Returns null when no BILLING address is on file. Consumed by
     * `Organization::getBillingAddressArray()` and snapshot freezers at invoice/bill issue time.
     *
     * @return array<string, mixed>|null
     */
    public function getBillingAddressArray(): ?array
    {
        $typeId = AddressType::query()
            ->where('name', AddressTypeEnum::BILLING->value)
            ->value('id');

        /** @var Address|null $row */
        $row = $this->address()
            ->when($typeId !== null, fn ($q) => $q->where('address_type_id', $typeId))
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'address' => (string) ($row->address ?? '') ?: null,
            'address_2' => (string) ($row->address_2 ?? '') ?: null,
            'city' => (string) ($row->city ?? '') ?: null,
            'state' => (string) ($row->state ?? '') ?: null,
            'zip' => (string) ($row->zip ?? '') ?: null,
            'country' => $row->countries_id !== null ? (string) $row->countries_id : null,
        ];
    }

    public function emails(): HasMany
    {
        return $this->hasMany(
            Contact::class,
            'peoples_id',
            'id'
        )->where(
            'contacts_types_id',
            ContactType::getByName('Email')->getId()
        );
    }

    // Define the relationship with the Organization model
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(
            Organization::class,
            'organizations_peoples',
            'peoples_id',
            'organizations_id'
        );
    }

    public function employmentHistory(): HasMany
    {
        return $this->hasMany(
            PeopleEmploymentHistory::class,
            'peoples_id',
            'id'
        );
    }

    public function phones(): HasMany
    {
        return $this->hasMany(
            Contact::class,
            'peoples_id',
            'id'
        )->where(
            'contacts_types_id',
            ContactType::getByName('Phone')->getId()
        );
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(
            PeopleSubscription::class,
            'peoples_id',
            'id'
        );
    }

    /**
     * @deprecated
     * @param bool $middleName
     */
    public function getFirstAndLastName($middleName = false): array
    {
        $name = explode(' ', $this->name);
        $firstName = $name[0];
        unset($name[0]);

        return [
            'firstName' => $this->firstname ?? trim($firstName),
            'middleName' => $this->middlename ?? null, //if there is no middle name we will return '
            'lastName' => $this->lastname ?? (isset($name[1]) ? implode(' ', $name) : ''),
        ];
    }

    /**
     * @psalm-suppress MixedReturnStatement
     */
    public function getEmails(): Collection
    {
        return $this->contacts()
                ->where(
                    'contacts_types_id',
                    ContactType::getByName(ContactTypeEnum::EMAIL->getName())->getId()
                )
                ->get();
    }

    public function getAllPhones(): Collection
    {
        $cellphoneTypeId = ContactType::getByName(ContactTypeEnum::CELLPHONE->getName())->getId();
        $phoneTypeId = ContactType::getByName(ContactTypeEnum::PHONE->getName())->getId();

        return $this->contacts()
                ->whereIn('contacts_types_id', [$phoneTypeId, $cellphoneTypeId])
                ->orderByRaw("FIELD(contacts_types_id, {$cellphoneTypeId}, {$phoneTypeId})")
                ->get();
    }

    /**
     * Cellphones first. One opted-out row closes its number on every row, as in
     * ConsentGuard::isDestinationOptedOut().
     *
     * @return Collection<int, Contact>
     */
    public function getCallablePhones(): Collection
    {
        $phones = $this->getAllPhones();
        $numberOf = fn (Contact $contact): string => Contact::normalizeValue(
            (string) $contact->value,
            (int) $contact->contacts_types_id
        );
        $optedOut = $phones->filter(fn (Contact $contact): bool => $contact->isOptedOut())->map($numberOf)->all();

        return $phones->reject(fn (Contact $contact): bool => in_array($numberOf($contact), $optedOut, true));
    }

    public function phoneToCall(): ?string
    {
        return $this->getCallablePhones()->first()?->value;
    }

    /**
     * @psalm-suppress MixedReturnStatement
     */
    public function getPhones(): Collection
    {
        return $this->contacts()
                ->where(
                    'contacts_types_id',
                    ContactType::getByName(ContactTypeEnum::PHONE->getName())->getId()
                )
                ->get();
    }

    /**
     * The person's contact of the first given kind they have one of, highest `weight` first. For a
     * reader that shows one phone or one email and a writer that must correct that same record.
     */
    public function getPriorityContact(ContactTypeEnum ...$types): ?Contact
    {
        foreach ($types as $type) {
            $contact = $this->contacts()
                ->where('contacts_types_id', $type->value)
                ->orderByDesc('weight')
                ->orderBy('id')
                ->first();

            if ($contact !== null) {
                return $contact;
            }
        }

        return null;
    }

    public function getCellPhones(): Collection
    {
        return $this->contacts()
                ->where(
                    'contacts_types_id',
                    ContactType::getByName(ContactTypeEnum::CELLPHONE->getName())->getId()
                )
                ->get();
    }

    /**
     * @todo move to laravel attributes.
     */
    public function getName(): string
    {
        $name = trim($this->firstname . ' ' . $this->middlename . ' ' . $this->lastname);

        return preg_replace('/\s+/', ' ', $name);
    }

    /**
     * Connector imports and bulk creates populate `name` and leave the firstname/lastname parts empty,
     * which is all getName() reads — so anything rendering a person to a human wants this, not getName().
     */
    public function getDisplayName(): string
    {
        $name = $this->getName();

        return $name !== '' ? $name : trim((string) $this->name);
    }

    #[Override]
    protected static function newFactory()
    {
        return new PeopleFactory();
    }

    public function addAddress(DataTransferObjectAddress $address): Address
    {
        $typeId = $address->address_type_id ?? AddressType::getByName(AddressTypeEnum::HOME->value, $this->app)->getId();

        $stored = Address::updateOrCreate(
            [
                'peoples_id' => $this->id,
                'address' => $address->address,
                'city' => $address->city,
                'state' => $address->state,
                'countries_id' => $address->country ? Countries::getByName($address->country)->getId() : null,
                'zip' => $address->zip,
            ],
            [
                'address_2' => $address->address_2,
                'address_type_id' => $typeId, // @todo move to search
                'is_default' => (int) $address->is_default,
                ...($address->county === null ? [] : ['county' => $address->county]),
            ]
        );

        // Keeps "a person with addresses has exactly one current address" true structurally, so
        // a guest checkout or an ID scan that only ever calls addAddress() still resolves.
        $this->ensureDefaultAddress();

        return $stored->refresh();
    }

    public function addDefaultAddress(DataTransferObjectAddress $address): Address
    {
        return $this->makeDefaultAddress($this->addAddress($address));
    }

    /**
     * For a source of truth (a CRM pull): edits the default row in place, because `addDefaultAddress()`
     * keys on the full address text and so turns every correction into a second row.
     */
    public function replaceDefaultAddress(DataTransferObjectAddress $address): Address
    {
        $current = $this->getDefaultAddress();

        if ($current === null) {
            return $this->addDefaultAddress($address);
        }

        $current->fill([
            'address' => $address->address,
            'address_2' => $address->address_2,
            'city' => $address->city,
            'state' => $address->state,
            'zip' => $address->zip,
            'city_id' => $address->city_id ?? $current->city_id,
            'state_id' => $address->state_id ?? $current->state_id,
            'countries_id' => $address->country_id ?? $current->countries_id,
            'address_type_id' => $address->address_type_id ?? $current->address_type_id,
        ]);
        $current->saveOrFail();

        return $this->makeDefaultAddress($current);
    }

    public function makeDefaultAddress(Address $address): Address
    {
        $address->is_default = 1;
        $address->saveOrFail();

        // A person has exactly one current address; leaving stale defaults behind makes
        // readers resolve the oldest row (usually a previous home) as the current one.
        $this->address()
            ->where('id', '!=', $address->getKey())
            ->where('is_default', 1)
            ->update(['is_default' => 0]);

        return $address;
    }

    public function getDefaultAddress(): ?Address
    {
        /** @var Address|null $address */
        $address = $this->address()->where('is_default', 1)->orderByDesc('id')->first()
            ?? $this->address()->orderByDesc('id')->first();

        return $address;
    }

    /**
     * `is_default` is opt-in on both the DTO and the column, so a person whose addresses all
     * arrived through `addAddress()` would otherwise carry no current address at all. Persists
     * the fallback `getDefaultAddress()` already resolves to.
     */
    public function ensureDefaultAddress(): ?Address
    {
        $address = $this->getDefaultAddress();

        if ($address !== null && ! $address->is_default) {
            $address->is_default = 1;
            $address->saveOrFail();
        }

        return $address;
    }

    public function addEmail(string $email, int $isOptOut = 0, int $weight = 0): Contact
    {
        return $this->addContact(
            ContactTypeEnum::EMAIL->getName(),
            $email,
            $isOptOut,
            $weight
        );
    }

    public function addPhone(string $phone, int $isOptOut = 0, int $weight = 0): Contact
    {
        return $this->addContact(
            ContactTypeEnum::PHONE->getName(),
            $phone,
            $isOptOut,
            $weight
        );
    }

    public function addCellPhone(string $phone, int $isOptOut = 0, int $weight = 0): Contact
    {
        return $this->addContact(
            ContactTypeEnum::CELLPHONE->getName(),
            $phone,
            $isOptOut,
            $weight
        );
    }

    public function addContact(
        string $typeName,
        string $value,
        int $isOptOut = 0,
        int $weight = 0
    ): Contact {
        $typeId = ContactType::getByName($typeName)->getId();

        // ContactObserver stores phones digits-only; match on that form or a "+1 809…" re-save duplicates.
        return Contact::updateOrCreate(
            [
                'peoples_id' => $this->id,
                'value' => Contact::isPhoneType($typeId) ? Contact::cleanPhone($value) : $value,
                'contacts_types_id' => $typeId,
            ],
            [
                'is_opt_out' => $isOptOut,
                'weight' => $weight,
            ]
        );
    }

    public function optOutPhoneContacts(): int
    {
        return $this->optOutContactsOfTypes(Contact::PHONE_TYPES);
    }

    public function optOutEmailContacts(): int
    {
        return $this->optOutContactsOfTypes(Contact::EMAIL_TYPES);
    }

    /**
     * Returns how many contacts actually changed. Rows already opted out are left out of the
     * UPDATE on purpose: Eloquent bumps `updated_at` on a bulk update, so without the guard a row
     * that was already opted out counts as changed whenever the clock has moved a second, and the
     * callers that act on `> 0` (the Reynolds consent note) would fire again.
     *
     * Updated by primary key: filtering the UPDATE itself lets MySQL pick the low-cardinality
     * is_opt_out / is_deleted indexes (or merge them), locking contacts of every other person that
     * share those values — which deadlocks against any concurrent contact insert.
     *
     * @param list<int>|null $types null opts out every contact
     */
    public function optOutContactsOfTypes(?array $types = null): int
    {
        $contactIds = $this->contacts()
            ->when($types !== null, fn ($query) => $query->whereIn('contacts_types_id', $types))
            ->where('is_opt_out', 0)
            ->pluck('id');

        if ($contactIds->isEmpty()) {
            return 0;
        }

        return Contact::query()
            ->whereKey($contactIds)
            ->where('is_opt_out', 0)
            ->update(['is_opt_out' => 1]);
    }

    public function setPhoneOptOut(string $phoneNumber, bool $optOut = true): int
    {
        return $this->phoneContactsMatching($phoneNumber)
            ->each(function (Contact $contact) use ($optOut): void {
                $contact->is_opt_out = (int) $optOut;
                $contact->saveOrFail();
            })
            ->count();
    }

    /**
     * Reopens every row holding the address, since one still opted out keeps it blocked.
     *
     * @param list<int> $types see contactsMatching()
     * @return int the contacts that changed
     */
    public function optInAddress(string $value, array $types): int
    {
        return $this->contactsMatching($value, $types)
            ->filter(fn (Contact $contact): bool => $contact->isOptedOut())
            ->each(fn (Contact $contact): bool => $contact->optIn())
            ->count();
    }

    public function setPhoneLandline(string $phoneNumber, bool $isLandline): int
    {
        return $this->phoneContactsMatching($phoneNumber)
            ->each(function (Contact $contact) use ($isLandline): void {
                $contact->set(ContactCustomFieldEnum::IS_LANDLINE->value, $isLandline);
            })
            ->count();
    }

    public function markPhoneNonFixedVoip(string $phoneNumber): int
    {
        return $this->phoneContactsMatching($phoneNumber)
            ->each(function (Contact $contact): void {
                $contact->is_nonfixed_voip = true;
                $contact->saveOrFail();
            })
            ->count();
    }

    public function isPhoneNonFixedVoip(string $phoneNumber): bool
    {
        return $this->phoneContactsMatching($phoneNumber)->contains(
            fn (Contact $contact): bool => $contact->isNonFixedVoip()
        );
    }

    public function isPhoneLandline(string $phoneNumber): bool
    {
        return $this->phoneContactsMatching($phoneNumber)->contains(fn (Contact $contact): bool => $contact->isLandline() === true);
    }

    /**
     * A dead number, whoever marked it (a carrier failure, a CRM rejection, an agent). An opt-out is
     * not this: that is the consent check's answer.
     */
    public function isPhoneUndeliverable(string $phoneNumber): bool
    {
        return $this->phoneContactsMatching($phoneNumber)->contains(
            fn (Contact $contact): bool => $contact->validation_status?->isPermanentFailure() === true
        );
    }

    /**
     * @return int the contacts that changed
     */
    public function markEmailBounced(string $email, ?CarbonInterface $at = null): int
    {
        $changed = new Collection();
        $newlyBounced = new Collection();

        // A second bounce on an address already hard-bounced moves its date only, not its status.
        foreach ($this->emailContactsMatching($email) as $contact) {
            $wasBounced = $contact->validation_status === ContactValidationStatusEnum::HARD_BOUNCE;

            if (! $contact->markBounce(permanent: true, at: $at)) {
                continue;
            }

            $changed->push($contact);

            if (! $wasBounced) {
                $newlyBounced->push($contact);
            }
        }

        $this->recordEmailStatus('bounced', $newlyBounced);

        return $changed->count();
    }

    /**
     * @return int the contacts that changed
     */
    public function markEmailVerified(string $email, ?CarbonInterface $at = null): int
    {
        $changed = $this->emailContactsMatching($email)
            ->filter(fn (Contact $contact): bool => $contact->markVerified($at));

        $this->recordEmailStatus('verified', $changed);

        return $changed->count();
    }

    protected function sourceDomainForLedger(): string
    {
        return 'Guild';
    }

    /**
     * On the person's ledger only when a contact changed, never per email event: a campaign would
     * otherwise write an entry for every delivery. Best-effort, the contact is already saved.
     */
    private function recordEmailStatus(string $status, Collection $changed): void
    {
        if ($changed->isEmpty()) {
            return;
        }

        try {
            $this->emitLedgerEvent(
                'guild.people.email_status',
                payload: ['status' => $status, 'contact_ids' => $changed->modelKeys()],
                actorType: 'System',
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function emailContactsMatching(string $email): Collection
    {
        return $this->contactsMatching($email, Contact::EMAIL_TYPES);
    }

    protected function phoneContactsMatching(string $phoneNumber): Collection
    {
        return $this->contactsMatching($phoneNumber, Contact::PHONE_TYPES);
    }

    /**
     * Every row holding the address: one number is often saved as both Phone and CellPhone.
     *
     * @param list<int> $types all of one kind (EMAIL_TYPES or PHONE_TYPES). Phone matching keeps the last
     *                         10 digits, so an email address read as a phone could match a real number.
     */
    public function contactsMatching(string $value, array $types): Collection
    {
        $normalized = Contact::normalizeValue($value, $types[0]);

        if ($normalized === '') {
            return new Collection();
        }

        return $this->contacts()
            ->whereIn('contacts_types_id', $types)
            ->get()
            ->filter(
                fn (Contact $contact): bool => Contact::normalizeValue(
                    (string) $contact->value,
                    (int) $contact->contacts_types_id,
                ) === $normalized,
            );
    }

    public static function findByEmailOrCreate(
        string $email,
        Companies $company,
        Users $user,
        ?string $name = null,
        ?Apps $app = null
    ): self {
        $app = $app ?? app(Apps::class);

        // Try to find existing person by email
        $person = self::whereHas('contacts', function ($query) use ($email) {
            $query->where('value', $email)
                  ->where('contacts_types_id', ContactType::getByName(ContactTypeEnum::EMAIL->getName())->getId());
        })->where('apps_id', $app->getId())
          ->first();

        if (! $person) {
            // Create new person if not found
            $person = new self();
            $person->apps_id = $app->getId();
            $person->companies_id = $company->getId();
            $person->users_id = $user->getId();
            $person->name = $name ?? explode('@', $email)[0];

            // Extract name parts if provided
            if ($name) {
                $nameParts = explode(' ', trim($name));
                $person->firstname = $nameParts[0] ?? '';
                $person->lastname = count($nameParts) > 1 ? end($nameParts) : '';
                if (count($nameParts) > 2) {
                    $person->middlename = implode(' ', array_slice($nameParts, 1, -1));
                }
            }

            $person->save();

            // Add email contact
            $person->addEmail($email);
        }

        return $person;
    }

    public static function findByPhoneOrCreate(
        string $phone,
        Companies $company,
        Users $user,
        ?string $name = null,
        ?Apps $app = null
    ): self {
        $app = $app ?? app(Apps::class);

        $phoneContactTypeIds = [
            ContactType::getByName(ContactTypeEnum::CELLPHONE->getName())->getId(),
            ContactType::getByName(ContactTypeEnum::PHONE->getName())->getId(),
            //ContactType::getByName(ContactTypeEnum::WORK_PHONE->getName())->getId(),
        ];

        $person = self::whereHas('contacts', function ($query) use ($phone, $phoneContactTypeIds) {
            $query->whereRaw("REGEXP_REPLACE(value, '[^0-9]', '') = REGEXP_REPLACE(?, '[^0-9]', '')", [$phone])
                  ->whereIn('contacts_types_id', $phoneContactTypeIds);
        })->where('apps_id', $app->getId())
          ->first();

        if (! $person) {
            // Create new person if not found
            $person = new self();
            $person->apps_id = $app->getId();
            $person->companies_id = $company->getId();
            $person->users_id = $user->getId();
            $person->name = $name ?? 'Unknown';

            // Extract name parts if provided
            if ($name) {
                $nameParts = explode(' ', trim($name));
                $person->firstname = $nameParts[0] ?? '';
                $person->lastname = count($nameParts) > 1 ? end($nameParts) : '';
                if (count($nameParts) > 2) {
                    $person->middlename = implode(' ', array_slice($nameParts, 1, -1));
                }
            }

            $person->save();

            // Add phone contact
            $person->addPhone($phone);
        }

        return $person;
    }

    /**
     * Get person by email.
     */
    public static function getByEmail(string $email, ?Apps $app = null): ?self
    {
        $app = $app ?? app(Apps::class);

        return self::whereHas('contacts', function ($query) use ($email) {
            $query->where('value', $email)
                  ->where('contacts_types_id', ContactType::getByName(ContactTypeEnum::EMAIL->getName())->getId());
        })->where('apps_id', $app->getId())
          ->where('is_deleted', 0)
          ->first();
    }

    /**
     * Get person by phone matching (strips non-numeric characters for comparison).
     */
    public static function getByPhoneMatchingValue(string $phone, Companies $company, Apps $app): ?self
    {
        return self::whereHas('contacts', function ($query) use ($phone) {
            $query->whereRaw("REGEXP_REPLACE(value, '[^0-9]', '') = REGEXP_REPLACE(?, '[^0-9]', '')", [$phone])
                  ->whereIn('contacts_types_id', [
                      ContactType::getByName(ContactTypeEnum::PHONE->getName())->getId(),
                      ContactType::getByName(ContactTypeEnum::CELLPHONE->getName())->getId(),
                  ]);
        })->where('apps_id', $app->getId())
          ->where('companies_id', $company?->getId())
          ->where('is_deleted', 0)
          ->first();
    }

    public static function getByMatchingValue(string $value, Companies $company, Apps $app): ?self
    {
        return self::whereHas('contacts', function ($query) use ($value) {
            $query->where('value', $value);
        })
            ->where('companies_id', $company->getId())
            ->where('apps_id', $app->getId())
            ->where('is_deleted', 0)
            ->first();
    }

    /**
     * Get all people by phone matching (strips non-numeric characters for comparison).
     */
    public static function getAllByPhoneMatchingValue(string $phone, Companies $company, Apps $app): Collection
    {
        return self::whereHas(
            'contacts',
            fn ($query) => $query->whereRaw("REGEXP_REPLACE(value, '[^0-9]', '') = REGEXP_REPLACE(?, '[^0-9]', '')", [$phone])
                ->whereIn('contacts_types_id', [
                    ContactType::getByName(ContactTypeEnum::PHONE->getName())->getId(),
                    ContactType::getByName(ContactTypeEnum::CELLPHONE->getName())->getId(),
                ])
        )->where('apps_id', $app->getId())
          ->where('companies_id', $company?->getId())
          ->where('is_deleted', 0)
          ->get();
    }

    public static function getAllByMatchingValue(string $value, Companies $company, Apps $app): Collection
    {
        return self::whereHas(
            'contacts',
            fn ($query) => $query->where('value', $value)
        )
            ->where('companies_id', $company->getId())
            ->where('apps_id', $app->getId())
            ->where('is_deleted', 0)
            ->get();
    }

    /**
     * A phone is also matched as a raw contact value, so a number stored under a non-phone
     * contact type still finds its person.
     */
    public static function getAllByPhoneOrEmail(
        ?string $phone,
        ?string $email,
        Companies $company,
        Apps $app
    ): Collection {
        $people = new Collection();

        if ($phone !== null && $phone !== '') {
            $people = $people
                ->merge(self::getAllByPhoneMatchingValue($phone, $company, $app))
                ->merge(self::getAllByMatchingValue($phone, $company, $app));
        }

        if ($email !== null && $email !== '') {
            $people = $people->merge(self::getAllByMatchingValue($email, $company, $app));
        }

        return $people->unique('id');
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return $this->is_deleted == 0;
    }

    public function searchableAs(): string
    {
        //$people = ! $this->searchableDeleteRecord() ? $this : $this->withTrashed()->find($this->id);
        $people = ! $this->searchableDeleteRecord() ? $this : $this->find($this->id);
        $app = $people->app ?? app(Apps::class);
        $customIndex = $app->get('app_custom_people_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'peoples');
    }

    public function toSearchableArray(): array
    {
        $contacts = $this->contacts()->get();

        $people = [
            'objectID' => $this->uuid,
            'id' => (string) $this->id,
            'name' => (string) $this->name,
            'firstname' => (string) $this->firstname,
            'middlename' => (string) $this->middlename,
            'lastname' => (string) $this->lastname,
            'companies_id' => $this->companies_id,
            'email' => $this->getEmails()->first()?->value,
            'phone' => $this->getAllPhones()->first()?->value,
            'emails' => $contacts
                ->filter(fn (Contact $contact) => Contact::isEmailType((int) $contact->contacts_types_id))
                ->map(fn (Contact $contact) => Str::lowerTrim($contact->value))
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'phones' => $contacts
                ->filter(fn (Contact $contact) => Contact::isPhoneType((int) $contact->contacts_types_id))
                ->flatMap(fn (Contact $contact) => Str::phoneSearchTerms($contact->value))
                ->unique()
                ->values()
                ->all(),
            'dob' => $this->dob,
            'apps_id' => $this->apps_id,
            'users_id' => $this->users_id,
            'created_at' => $this->created_at->getTimestamp(),
            'updated_at' => $this->updated_at->getTimestamp(),
            'files' => $this->getFiles()->take(5)->map(function ($files) { //for now limit
                return [
                    'uuid' => $files->uuid,
                    'name' => $files->name,
                    'url' => $files->url,
                    'size' => $files->size,
                    'field_name' => $files->field_name,
                    'attributes' => $files->attributes,
                ];
            }),
            'organizations' => $this->organizations()->get()->map(function ($organization) {
                return [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'tier' => 1,
                ];
            }),
            'employment_history' => $this->employmentHistory()->get()->map(function ($employmentHistory) {
                return [
                    'position' => $employmentHistory->position,
                    'start_date' => $employmentHistory->start_date,
                    'end_date' => $employmentHistory->end_date,
                    'organization' => $employmentHistory->organization,
                ];
            }),
            'tags' => $this->tags->map(function ($tag) {
                return $tag->name;
            }),
            'custom_fields' => []/* $this->customFields()->get()->map(function ($customField) {
                return [
                    $customField->name => $customField->value,
                ];
            }) */,
            'contacts' => $this->contacts()->get()->map(function ($contact) {
                return [
                    'type' => $contact->type->name,
                    'value' => $contact->value,
                ];
            }),
            'address' => $this->address()->get()->map(function ($address) {
                return [
                    'address' => $address->address,
                    'address_2' => $address->address_2,
                    'city' => $address->city,
                    'state' => $address->state,
                    'country' => $address?->country?->name,
                    'zip' => $address->zip,
                ];
            }),
        ];

        return $people;
    }

    /**
     * The Typesense schema to be created for the People model.
     */
    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'objectID',
                    'type' => 'string',
                ],
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'name',
                    'type' => 'string',
                    'sort' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'email',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'phone',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'emails',
                    'type' => 'string[]',
                    'optional' => true,
                ],
                [
                    'name' => 'phones',
                    'type' => 'string[]',
                    'optional' => true,
                ],
                [
                    'name' => 'firstname',
                    'type' => 'string',
                    'sort' => true,
                ],
                [
                    'name' => 'middlename',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'lastname',
                    'type' => 'string',
                    'sort' => true,
                ],
                [
                    'name' => 'companies_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
                [
                    'name' => 'dob',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'users_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'created_at',
                    'type' => 'int64',
                    'sort' => true,
                ],
                [
                    'name' => 'updated_at',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'files',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'organizations',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'employment_history',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'tags',
                    'type' => 'string[]',
                    'optional' => true,
                    'facet' => true,
                ],
                [
                    'name' => 'custom_fields',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'contacts',
                    'type' => 'object[]',
                    'optional' => true,
                ],
                [
                    'name' => 'address',
                    'type' => 'object[]',
                    'optional' => true,
                ],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => true,  // Enable nested fields support for complex objects
        ];
    }

    public static function search($query = '', $callback = null)
    {
        $app = app(Apps::class);
        $user = auth()->user();

        $app->fireWorkflow(
            event: WorkflowEnum::SEARCH->value,
            params: [
                'search' => trim($query),
                'search_type' => 'people',
                'user' => $user instanceof UserInterface ? $user : null,
                'company' => $user instanceof UserInterface ? $user->getCurrentCompany() : null,
            ]
        );

        $query = self::traitSearch(Str::phoneSearchQuery((string) $query), $callback)->where('apps_id', $app->getId());

        /*         if ($user instanceof UserInterface && ! $user->isAppOwner()) {
                    $query->where('companies_id', $user->getCurrentCompany()->getId());
                } */

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->where('companies_id', $user->getCurrentCompany()->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options([
                'query_by' => $query->model->queryByLiveFields('name,firstname,lastname,email,phone,emails,phones'),
            ]);
        }

        return $query;
    }

    public function getDriverLicense(): ?DriverLicense
    {
        $legacyScan = $this->get('get_docs_drivers_license');
        $legacy = is_array($legacyScan) ? DriverLicense::fromScan($legacyScan) : null;

        $number = $this->license_number
            ?: ($this->get('drivers_license_number') ?: $legacy?->number);

        if (empty($number)) {
            return null;
        }

        $state = DriverLicense::normalizeState($this->license_state) ?? $legacy?->state;
        if ($state === null) {
            $state = DriverLicense::normalizeState($this->getDefaultAddress()?->state);
        }

        return new DriverLicense(
            number: (string) $number,
            state: $state,
            expirationDate: $this->license_expiration_date
                ? Carbon::parse($this->license_expiration_date)
                : $legacy?->expirationDate,
            dob: $this->dob ? Carbon::parse($this->dob) : $legacy?->dob,
            firstname: $this->firstname,
            middlename: $this->middlename,
            lastname: $this->lastname,
            address: $legacy?->address,
        );
    }

    /**
     * @return array{driversLicenseNumber: string, driversLicenseState: string|null}|null
     */
    public function getDriverLicenseData(): ?array
    {
        return $this->getDriverLicense()?->toDriveCentricArray();
    }

    public function getPhoto(): ?FilesystemEntities
    {
        $app = app(Apps::class);
        $defaultAvatarId = $app->get(AppSettingsEnums::DEFAULT_USER_AVATAR->getValue());

        return $this->getFileByName('photo') ?: ($defaultAvatarId ? FilesystemEntitiesRepository::getFileFromEntityById($defaultAvatarId) : null);
    }

    /**
     * The mode kept on the person: what ApplyAiModeAction replicated from their active lead, or
     * what was set by hand on a person with no lead.
     */
    public function getAiMode(): ?IntelligenceModeEnum
    {
        if ($state = $this->aiState()) {
            return new PeopleAiStateService()->effectiveMode($state, $this);
        }

        return IntelligenceModeEnum::tryFrom((string) $this->get(IntelligenceConfigurationEnum::AI_MODE->value));
    }

    /**
     * Null while each lead still keeps its own settings: the setting is off, or the person was never enrolled.
     */
    public function aiState(): ?PeopleAiState
    {
        return new PeopleAiStateService()->read($this);
    }

    /**
     * A conversation is the person's, so its agent asks the person. Off on either side silences
     * it: the lead the conversation is about (the person's active one unless told otherwise), or
     * the person's own mode when it was pinned by hand. Unpinned, the person's copy is only a
     * lead type's default for one moment of the day, and the lead is the one that resolves it.
     */
    public function isAiMuted(?Lead $lead = null): bool
    {
        if ($state = $this->aiState()) {
            return new PeopleAiStateService()->effectiveMode($state, $this, $lead)->isOff();
        }

        $lead ??= LeadsRepository::getPeopleActiveLead($this);

        if ($lead?->isAiMuted()) {
            return true;
        }

        return (bool) $this->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value)
            && ($this->getAiMode()?->isOff() ?? false);
    }

    /**
     * The row also holds a driving licence and third-party contact ids, which an HTML template could
     * ship to any host through an image URL, so a template sees this list and nothing else.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toTemplateData(): array
    {
        return [
            'id' => $this->getId(),
            'uuid' => $this->uuid,
            'name' => $this->name,
            'firstname' => $this->firstname,
            'middlename' => $this->middlename,
            'lastname' => $this->lastname,
            'dob' => $this->dob,
            'email' => $this->getEmails()->first()?->value,
            'phone' => $this->getAllPhones()->first()?->value,
            'custom_fields' => $this->getAllCustomFields(),
        ];
    }
}
