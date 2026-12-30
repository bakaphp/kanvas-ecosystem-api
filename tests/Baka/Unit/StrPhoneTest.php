<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\Str;
use Tests\TestCaseUnit;

final class StrPhoneTest extends TestCaseUnit
{
    public function testAPhoneLikeValueHasDigitsAndNoLetters(): void
    {
        $this->assertTrue(Str::isPhoneLike('+1 (404) 790-7130'));
        $this->assertTrue(Str::isPhoneLike('8095550211'));
        $this->assertFalse(Str::isPhoneLike('do.1632950178139894'));
        $this->assertFalse(Str::isPhoneLike('DO_18095551234'));
        $this->assertFalse(Str::isPhoneLike('Ana'));
        $this->assertFalse(Str::isPhoneLike(''));
        $this->assertFalse(Str::isPhoneLike(null));
    }

    public function testIsE164AcceptsOnlyStrictNumbers(): void
    {
        $this->assertTrue(Str::isE164('+18095550100'));
        $this->assertTrue(Str::isE164('+4420794600'));
        $this->assertFalse(Str::isE164('8095550100'));
        $this->assertFalse(Str::isE164('+1 809 555 0100'));
        $this->assertFalse(Str::isE164('+0123456789'));
        $this->assertFalse(Str::isE164('+123'));
        $this->assertFalse(Str::isE164(null));
    }

    public function testToE164PrependsPlusOneFor10DigitUsNumber(): void
    {
        $this->assertSame('+14047907130', Str::toE164('4047907130'));
    }

    public function testToE164PreservesUsNumberWithCountryCode(): void
    {
        $this->assertSame('+14047907130', Str::toE164('14047907130'));
    }

    public function testToE164KeepsExistingE164(): void
    {
        $this->assertSame('+14047907130', Str::toE164('+14047907130'));
    }

    public function testToE164StripsDashesAndParens(): void
    {
        $this->assertSame('+14047907130', Str::toE164('(404) 790-7130'));
        $this->assertSame('+14047907130', Str::toE164('404-790-7130'));
        $this->assertSame('+14047907130', Str::toE164('+1 (404) 790-7130'));
    }

    public function testToE164StripsSpaces(): void
    {
        $this->assertSame('+14047907130', Str::toE164(' 404 790 7130 '));
    }

    public function testToE164SupportsDominicanAreaCodes(): void
    {
        $this->assertSame('+18098646241', Str::toE164('8098646241'));
        $this->assertSame('+18298646241', Str::toE164('829-864-6241'));
        $this->assertSame('+18498646241', Str::toE164('+1 849 864 6241'));
    }

    public function testToE164InternationalNumberKeepsCountryCodeAndAddsPlus(): void
    {
        $this->assertSame('+442012345678', Str::toE164('442012345678'));
        $this->assertSame('+442012345678', Str::toE164('+44 20 1234 5678'));
    }

    public function testToE164ReturnsEmptyStringForEmptyOrNullInput(): void
    {
        $this->assertSame('', Str::toE164(null));
        $this->assertSame('', Str::toE164(''));
        $this->assertSame('', Str::toE164('---'));
    }

    public function testToE164RespectsCustomDefaultCountryCode(): void
    {
        $this->assertSame('+525512345678', Str::toE164('5512345678', '52'));
        // 11+ digit input ignores the default; the digits already imply a country code.
        $this->assertSame('+525512345678', Str::toE164('525512345678', '1'));
    }

    public function testToE164NeverDoublesPlusOnAlreadyPrefixedShortInput(): void
    {
        // `+` plus 10 digits — `digitsOnly` strips the +, then the 10-digit branch adds +1.
        $this->assertSame('+14047907130', Str::toE164('+4047907130'));
    }

    public function testToNanpE164RepairsNorthAmericanNumbersAndRefusesTheRest(): void
    {
        foreach (['3055550100', '13055550100', '+13055550100', '+3055550100', '(305) 555-0100'] as $phone) {
            $this->assertSame('+13055550100', Str::toNanpE164($phone), $phone);
        }

        foreach ([null, '', 'n/a', '5550100', '34612345678', '+34612345678', '305-555-0100 x12', '1055550100', '3051550100'] as $phone) {
            $this->assertNull(Str::toNanpE164($phone), (string) $phone);
        }
    }

    public function testPhoneSearchTermsIndexesNanpNumberInBothForms(): void
    {
        $this->assertSame(['18095551234', '8095551234'], Str::phoneSearchTerms('+1 (809) 555-1234'));
        $this->assertSame(['8095551234'], Str::phoneSearchTerms('809-555-1234'));
        $this->assertSame(['442012345678'], Str::phoneSearchTerms('+44 20 1234 5678'));
        $this->assertSame([], Str::phoneSearchTerms(null));
        $this->assertSame([], Str::phoneSearchTerms('n/a'));
    }

    public function testPhoneSearchQueryCollapsesPhoneShapedQueriesToDigits(): void
    {
        $this->assertSame('8095551234', Str::phoneSearchQuery('809-555-1234'));
        $this->assertSame('18095551234', Str::phoneSearchQuery(' +1 (809) 555 1234 '));
        $this->assertSame('John 809-555-1234', Str::phoneSearchQuery('John 809-555-1234'));
        $this->assertSame('2024', Str::phoneSearchQuery('2024'));
        $this->assertSame('acme', Str::phoneSearchQuery('acme'));
    }
}
