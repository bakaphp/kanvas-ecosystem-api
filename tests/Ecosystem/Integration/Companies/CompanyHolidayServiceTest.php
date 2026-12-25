<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Companies;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Enums\SpecialDayTypeEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Services\CompanyHolidayService;
use Tests\TestCase;

class CompanyHolidayServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    public function testRecognizedHolidayWithFuzzyNameMatch(): void
    {
        $company = auth()->user()->getCurrentCompany();
        // Typo'd / variant free-text values like the UI produces.
        $company->set(ConfigurationEnum::RECOGNIZED_HOLIDAY_DAYS->value, ['Thanksgiving', 'Chrismas Eve']);
        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, []);

        // Thanksgiving 2026 = 4th Thursday of November.
        Carbon::setTestNow(Carbon::create(2026, 11, 26, 12));

        $result = new CompanyHolidayService($company)->check();

        $this->assertTrue($result['is_holiday']);
        $this->assertTrue($result['is_recognized_holiday']);
        $this->assertFalse($result['is_a_working_day']);
        $this->assertSame('Thanksgiving Day', $result['holiday_info']['holiday']);

        Carbon::setTestNow();
    }

    public function testNonFederalRecognizedHolidayFathersDay(): void
    {
        $company = auth()->user()->getCurrentCompany();
        $company->set(ConfigurationEnum::RECOGNIZED_HOLIDAY_DAYS->value, ['Fathers Day']);
        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Fathers Day']);

        // Father's Day 2026 = 3rd Sunday of June.
        Carbon::setTestNow(Carbon::create(2026, 6, 21, 12));

        $result = new CompanyHolidayService($company)->check();

        $this->assertTrue($result['is_holiday']);
        $this->assertTrue($result['is_recognized_holiday']);
        $this->assertTrue($result['is_a_working_day']);
        $this->assertSame("Father's Day", $result['holiday_info']['holiday']);

        Carbon::setTestNow();
    }

    public function testAnOrdinaryOpenDayIsAWorkingDay(): void
    {
        $company = $this->companyOpenOnSaturdays();

        // Saturday 2026-12-19: no holiday, and the company opens 08:00 - 16:00.
        $result = new CompanyHolidayService($company)->check(Carbon::parse('2026-12-19', 'America/New_York'));

        $this->assertFalse($result['is_holiday']);
        $this->assertFalse($result['is_recognized_holiday']);
        $this->assertTrue($result['is_a_working_day']);
        $this->assertNull($result['holiday_info']);
    }

    public function testAnOrdinaryClosedDayIsNotAWorkingDay(): void
    {
        $company = $this->companyOpenOnSaturdays();

        // Sunday 2026-12-20: no holiday, closed.
        $result = new CompanyHolidayService($company)->check(Carbon::parse('2026-12-20', 'America/New_York'));

        $this->assertFalse($result['is_holiday']);
        $this->assertFalse($result['is_a_working_day']);
    }

    public function testANamedDayTheCompanyDoesNotCloseForFollowsTheSchedule(): void
    {
        $company = $this->companyOpenOnSaturdays();

        // Halloween 2026 is a Saturday: not a public holiday, and not one this company recognizes.
        $result = new CompanyHolidayService($company)->check(Carbon::parse('2026-10-31', 'America/New_York'));

        $this->assertFalse($result['is_holiday']);
        $this->assertTrue($result['is_a_working_day']);
    }

    public function testAPublicHolidayTheCompanyDoesNotWorkIsNotAWorkingDay(): void
    {
        $company = $this->companyOpenOnSaturdays();

        // Independence Day 2026 is a Saturday the schedule has hours for.
        $result = new CompanyHolidayService($company)->check(Carbon::parse('2026-07-04', 'America/New_York'));

        $this->assertFalse($result['is_a_working_day']);
    }

    public function testADateTheCompanyClosedIsNotAWorkingDayAndNotAHoliday(): void
    {
        $company = $this->companyOpenOnSaturdays();
        $company->set(ConfigurationEnum::SPECIAL_DAYS->value, [
            ['date' => '2026-12-19', 'type' => SpecialDayTypeEnum::FULL_DAY->value, 'name' => 'Inventory count'],
        ]);

        // Saturday 2026-12-19: no holiday, and the schedule has 08:00 - 16:00 for it.
        $result = new CompanyHolidayService($company)->check(Carbon::parse('2026-12-19', 'America/New_York'));

        $this->assertFalse($result['is_a_working_day']);
        $this->assertTrue($result['is_closed_date']);
        $this->assertSame('Inventory count', $result['closed_date_reason']);
        $this->assertFalse($result['is_holiday']);

        $nextSaturday = new CompanyHolidayService($company)->check(Carbon::parse('2026-12-26', 'America/New_York'));

        $this->assertTrue($nextSaturday['is_a_working_day']);
        $this->assertFalse($nextSaturday['is_closed_date']);
        $this->assertNull($nextSaturday['closed_date_reason']);
    }

    public function testADateTheCompanyClosedWinsOverAHolidayItWorks(): void
    {
        $company = $this->companyOpenOnSaturdays();
        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Independence Day']);
        $independenceDay = Carbon::parse('2026-07-04', 'America/New_York');

        $this->assertTrue(new CompanyHolidayService($company)->check($independenceDay)['is_a_working_day']);

        $company->set(ConfigurationEnum::SPECIAL_DAYS->value, [
            ['date' => '2026-07-04', 'type' => SpecialDayTypeEnum::FULL_DAY->value],
        ]);

        $result = new CompanyHolidayService($company)->check($independenceDay);

        $this->assertFalse($result['is_a_working_day']);
        $this->assertSame('Closed for the day', $result['closed_date_reason']);
    }

    public function testEpiphanyTurnedOnClosesTheCompanyUnlessItWorksIt(): void
    {
        $company = $this->companyOpenOnSaturdays();
        $company->set('holiday_epiphany', true);

        // 2029-01-06 is a Saturday the schedule has hours for.
        $epiphany = Carbon::parse('2029-01-06', 'America/New_York');

        $this->assertFalse(new CompanyHolidayService($company)->check($epiphany)['is_a_working_day']);

        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Epiphany']);

        $this->assertTrue(new CompanyHolidayService($company)->check($epiphany)['is_a_working_day']);
    }

    public function testAGivenDateIsReadAsACalendarDateWhateverItsTimezone(): void
    {
        $company = $this->companyOpenOnSaturdays();

        // Midnight UTC on Saturday is still Friday in New York; the caller asked about Saturday.
        $result = new CompanyHolidayService($company)->check(Carbon::create(2026, 12, 19));

        $this->assertSame('2026-12-19', $result['date_checked']);
        $this->assertTrue($result['is_a_working_day']);
    }

    public function testTodayIsTheCompanysDateNotTheServers(): void
    {
        $company = $this->companyOpenOnSaturdays();

        // 03:00 UTC on Sunday is still Saturday evening in New York.
        Carbon::setTestNow(Carbon::parse('2026-12-20 03:00:00', 'UTC'));

        $result = new CompanyHolidayService($company)->check();

        $this->assertSame('2026-12-19', $result['date_checked']);
        $this->assertTrue($result['is_a_working_day']);

        Carbon::setTestNow();
    }

    public function testFederalHolidayNotInRecognizedListReportsNotHoliday(): void
    {
        $company = auth()->user()->getCurrentCompany();
        // When a recognized list is configured, only recognized holidays count as "is_holiday".
        $company->set(ConfigurationEnum::RECOGNIZED_HOLIDAY_DAYS->value, ['Christmas']);
        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, []);

        // Independence Day 2026 — a federal holiday the company does not recognize.
        Carbon::setTestNow(Carbon::create(2026, 7, 4, 12));

        $result = new CompanyHolidayService($company)->check();

        $this->assertFalse($result['is_holiday']);
        $this->assertFalse($result['is_recognized_holiday']);

        Carbon::setTestNow();
    }

    public function testFederalHolidayCountsWhenNoRecognizedListConfigured(): void
    {
        $company = auth()->user()->getCurrentCompany();
        // No recognized list configured — fall back to "any resolved holiday is a holiday".
        $company->set(ConfigurationEnum::RECOGNIZED_HOLIDAY_DAYS->value, []);
        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, []);

        Carbon::setTestNow(Carbon::create(2026, 7, 4, 12));

        $result = new CompanyHolidayService($company)->check();

        $this->assertTrue($result['is_holiday']);
        $this->assertFalse($result['is_recognized_holiday']);
        $this->assertSame('Independence Day', $result['holiday_info']['holiday']);

        Carbon::setTestNow();
    }

    private function companyOpenOnSaturdays(): Companies
    {
        $company = Companies::factory()->create();
        $company->timezone = 'America/New_York';
        $company->set(ConfigurationEnum::RECOGNIZED_HOLIDAY_DAYS->value, ['Christmas']);
        $company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, []);
        $company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'Saturday' => '08:00 - 16:00',
            'Sunday' => 'Closed',
        ]);

        return $company;
    }
}
