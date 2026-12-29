<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Models;

use Baka\Support\Str;
use Baka\Traits\NoAppRelationshipTrait;
use Baka\Traits\NoCompanyRelationshipTrait;
use Baka\Traits\SoftDeletesTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Guild\Customers\Enums\ContactCustomFieldEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Enums\ContactValidationStatusEnum;
use Kanvas\Guild\Customers\Factories\ContactFactory;
use Kanvas\Guild\Customers\Observers\ContactObserver;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Override;

/**
 * Class Contacts.
 *
 * @property int                          $id
 * @property int                          $contacts_types_id
 * @property int                          $peoples_id
 * @property string                       $value
 * @property int                          $is_opt_out
 * @property int                          $weight
 * @property ContactValidationStatusEnum  $validation_status
 * @property bool                         $is_nonfixed_voip
 * @property Carbon|null                  $bounced_at
 * @property Carbon|null                  $verified_at
 */
#[ObservedBy(ContactObserver::class)]
class Contact extends BaseModel
{
    use NoAppRelationshipTrait;
    use NoCompanyRelationshipTrait;
    use CanUseWorkflow;
    use SoftDeletesTrait;

    public const DELETED_AT = 'is_deleted';

    /**
     * The address stays on the stored ledger row (the audit names what was removed) but never reaches
     * the public ledger channels.
     */
    public const array LEDGER_BROADCAST_HIDDEN_FIELDS = ['value'];

    public const PHONE_TYPES = [
        ContactTypeEnum::PHONE->value,
        ContactTypeEnum::CELLPHONE->value,
        ContactTypeEnum::WORK_PHONE->value,
    ];

    /**
     * Every type that holds an email address.
     *
     * Three types for one thing is redundant — which slot an address landed in is not a property of
     * the address, and "second" is already expressed by there being two rows. The split is history,
     * not design, and it cannot be collapsed from here: `Secondary Email` alone holds ~18k rows.
     *
     * Until it is, anything asking "does this person have an email" must ask about all of them. 384
     * people have no `Email` row and a perfectly good address under one of the others; matching only
     * the first type reports every one of them as uncontactable.
     *
     * The legacy `Second Email` type (7) is deliberately NOT here: every one of the 137 people with
     * such a row also has one of the types above, so it changes no answer and does not earn a case.
     */
    public const array EMAIL_TYPES = [
        ContactTypeEnum::EMAIL->value,
        ContactTypeEnum::PRIMARY_EMAIL->value,
        ContactTypeEnum::SECONDARY_EMAIL->value,
    ];

    protected $table = 'peoples_contacts';
    protected $guarded = [];

    public function trashed()
    {
        return (bool) $this->{$this->getDeletedAtColumn()};
    }

    #[Override]
    public function casts(): array
    {
        return [
            'value' => 'string',
            'is_opt_out' => 'integer',
            'weight' => 'integer',
            'is_deleted' => 'boolean',
            'validation_status' => ContactValidationStatusEnum::class,
            'bounced_at' => 'datetime',
            'verified_at' => 'datetime',
            'is_nonfixed_voip' => 'boolean',
        ];
    }

    /** Not opted out and not a permanent failure — soft bounces stay deliverable. */
    public function scopeDeliverable(Builder $query): Builder
    {
        return $query->where('is_opt_out', 0)
            ->whereNotIn('validation_status', [
                ContactValidationStatusEnum::HARD_BOUNCE->value,
                ContactValidationStatusEnum::INVALID->value,
            ]);
    }

    /**
     * @param CarbonInterface|null $at when the bounce happened. One older than the address's
     *                                 verification is a stale event and changes nothing, and
     *                                 `bounced_at` never moves back, so two bounces reported out of
     *                                 order still outrank a delivery that happened between them.
     *
     * @return bool whether the contact changed
     */
    public function markBounce(bool $permanent, ?CarbonInterface $at = null): bool
    {
        $at ??= Carbon::now();

        if ($this->verified_at !== null && $at->lt($this->verified_at)) {
            return false;
        }

        $this->validation_status = $permanent
            ? ContactValidationStatusEnum::HARD_BOUNCE
            : ContactValidationStatusEnum::SOFT_BOUNCE;
        $this->bounced_at = $this->bounced_at?->gt($at) ? $this->bounced_at : $at;
        $this->verified_at = null;

        return $this->saveOrFail();
    }

    /**
     * Mail is known to reach the address: it was delivered, opened or clicked, or address
     * validation found it deliverable. Only the first proof is stamped, so steady delivery does not
     * rewrite the row (and fire its workflow) on every email; one older than the last bounce is a
     * stale event and changes nothing.
     *
     * @return bool whether the contact changed
     */
    public function markVerified(?CarbonInterface $at = null): bool
    {
        $at ??= Carbon::now();

        if ($this->bounced_at !== null && $at->lt($this->bounced_at)) {
            return false;
        }

        if ($this->verified_at !== null && $this->validation_status === ContactValidationStatusEnum::VALID) {
            return false;
        }

        $this->validation_status = ContactValidationStatusEnum::VALID;
        $this->bounced_at = null;
        $this->verified_at = $at;

        return $this->saveOrFail();
    }

    /** Null until a Twilio Lookup has classified the number. */
    public function isLandline(): ?bool
    {
        $value = $this->get(ContactCustomFieldEnum::IS_LANDLINE->value);

        return $value === null ? null : (bool) $value;
    }

    /** A VoIP line (nonFixedVoip, for now fixedVoip too) a Lookup found on a carrier that carries no texts. */
    public function isNonFixedVoip(): bool
    {
        return (bool) $this->is_nonfixed_voip;
    }

    public function markInvalid(): bool
    {
        $this->validation_status = ContactValidationStatusEnum::INVALID;
        $this->bounced_at = Carbon::now();
        $this->verified_at = null;

        return $this->saveOrFail();
    }

    /** Reset to deliverable, e.g. after Apollo replaces a hard-bounced email. */
    public function markValid(): bool
    {
        $this->validation_status = ContactValidationStatusEnum::VALID;
        $this->bounced_at = null;

        return $this->saveOrFail();
    }

    public function isDeliverable(): bool
    {
        return ! $this->isOptedOut() && ! $this->validation_status->isPermanentFailure();
    }

    public function validationStatusValue(): string
    {
        return $this->validation_status->value;
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(
            People::class,
            'peoples_id',
            'id'
        );
    }

    #[Override]
    public function nervousSystemTenantOwner(): ?Model
    {
        return $this->people;
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(
            ContactType::class,
            'contacts_types_id',
            'id'
        );
    }

    public function getCleanPhone(): string
    {
        return self::cleanPhone($this->value);
    }

    public static function isPhoneType(int $contactsTypesId): bool
    {
        return in_array($contactsTypesId, self::PHONE_TYPES, true);
    }

    public static function isEmailType(int $contactsTypesId): bool
    {
        return in_array($contactsTypesId, self::EMAIL_TYPES, true);
    }

    /**
     * @return list<int> the types whose address a message on the channel can come from
     */
    public static function typesForChannel(string $channel): array
    {
        return $channel === ChannelTypeEnum::EMAIL->value ? self::EMAIL_TYPES : self::PHONE_TYPES;
    }

    /**
     * @return list<int> the types that hold the same kind of address as this contact
     */
    public function typesOfSameKind(): array
    {
        $typeId = (int) $this->contacts_types_id;

        return match (true) {
            self::isPhoneType($typeId) => self::PHONE_TYPES,
            self::isEmailType($typeId) => self::EMAIL_TYPES,
            default => [$typeId],
        };
    }

    /**
     * Strip a phone to bare digits — the form we STORE (keeps the country code).
     * Single source of truth, used by the observer on write and by normalizeValue on match.
     *
     * Example: "+1 (201) 123-4567" => "12011234567"
     */
    public static function cleanPhone(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    public function opOut(): bool
    {
        $this->is_opt_out = 1;
        $this->saveOrFail();

        return true;
    }

    public function optIn(): bool
    {
        $this->is_opt_out = 0;
        $this->saveOrFail();

        return true;
    }

    public function isOptedOut(): bool
    {
        return $this->is_opt_out === 1;
    }

    /**
     * Canonical form used to MATCH a contact (dedup + lookup) — NOT what we store.
     *  - phone: last 10 digits (so a +1 / formatting can't look like a new number)
     *  - email: lowercased + trimmed
     *  - other: trimmed
     *
     * Example: phone "+1 (201) 123-4567" => "2011234567" ; email " Snow@X.io " => "snow@x.io"
     */
    public static function normalizeValue(string $value, int $contactsTypesId): string
    {
        if (self::isPhoneType($contactsTypesId)) {
            $digits = self::cleanPhone($value);

            // Canonical NANP form: compare on the last 10 digits so a country-code prefix
            // (e.g. +1) or local formatting can't make the same number look like a new contact.
            return strlen($digits) > 10 ? substr($digits, -10) : $digits;
        }

        // Every email type, not just the first: a `Primary Email` normalized by trim() alone dedups
        // case-sensitively, so "Snow@X.io" and "snow@x.io" are stored as two contacts for one address.
        if (self::isEmailType($contactsTypesId)) {
            return Str::lowerTrim($value);
        }

        return trim($value);
    }

    #[Override]
    protected static function newFactory()
    {
        return new ContactFactory();
    }
}
