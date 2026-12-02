<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Enums;

use Kanvas\Guild\Customers\Models\Contact;

enum PeopleMatchByEnum: string
{
    case NAME = 'name';
    case EMAIL = 'email';
    case PHONE = 'phone';

    private const int MIN_PHONE_DIGITS = 7;

    /**
     * What one value of a list is, so a column mixing emails and phones needs nobody to say which.
     */
    public static function detect(string $value): self
    {
        if (str_contains($value, '@')) {
            return self::EMAIL;
        }

        $looksLikeAPhone = preg_match('/^[\d\s().+\-\/]+$/', $value) === 1
            && strlen(Contact::cleanPhone($value)) >= self::MIN_PHONE_DIGITS;

        return $looksLikeAPhone ? self::PHONE : self::NAME;
    }

    /**
     * The form two values are compared in: the same one a contact is deduplicated by when it is stored.
     */
    public function normalize(string $value): string
    {
        return match ($this) {
            self::EMAIL => Contact::normalizeValue($value, ContactTypeEnum::EMAIL->value),
            self::PHONE => Contact::normalizeValue($value, ContactTypeEnum::PHONE->value),
            self::NAME => trim($value),
        };
    }
}
