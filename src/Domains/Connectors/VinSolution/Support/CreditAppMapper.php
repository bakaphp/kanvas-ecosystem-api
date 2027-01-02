<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Support;

final class CreditAppMapper
{
    public const string OWNER = 'Homeowner';
    public const string RENT = 'Rent';
    public const string FAMILY = 'Family';
    public const string OTHER = 'Other';
    public const string EMPLOYED = 'Employed';
    public const string MILITARY = 'Active Military';
    public const string RETIRED = 'Retired';
    public const string UNEMPLOYED = 'Unemployed';
    public const string WEEKLY = 'Weekly';
    public const string BIWEEKLY = 'BiWeekly';
    public const string MONTHLY = 'Monthly';
    public const string ANNUAL = 'Annual';

    public static function residenceType(mixed $value): string
    {
        return match (self::normalize($value)) {
            'own', 'mortgage', 'ownfreeclear' => self::OWNER,
            'rent', 'renting' => self::RENT,
            'relative', 'withrelatives' => self::FAMILY,
            default => self::OTHER,
        };
    }

    public static function employmentStatus(mixed $value): string
    {
        return match (self::normalize($value)) {
            'parttime', 'fulltime', 'seasonal', 'temporary', 'employed',
            'selfemployed', 'contract', 'contractor' => self::EMPLOYED,
            'notapplicable', 'unemployed' => self::UNEMPLOYED,
            'military', 'activemilitary' => self::MILITARY,
            'retired' => self::RETIRED,
            default => self::OTHER,
        };
    }

    public static function incomeInterval(mixed $value): string
    {
        return match (self::normalize($value)) {
            'weekly' => self::WEEKLY,
            'biweekly' => self::BIWEEKLY,
            'yearly' => self::ANNUAL,
            default => self::MONTHLY,
        };
    }

    private static function normalize(mixed $value): string
    {
        return is_string($value) ? strtolower(preg_replace('/[\s\p{P}]+/u', '', $value) ?? '') : '';
    }
}
