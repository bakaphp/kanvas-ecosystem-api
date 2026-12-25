<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Companies;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Enums\SpecialDayTypeEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CompanyInformationTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CompanyWorkHoursTool as NeuronCompanyWorkHoursTool;
use Tests\TestCase;

final class BusinessHoursTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        // A dedicated company: the hours are persisted settings.
        $this->company = Companies::factory()->create();
        $this->company->timezone = 'America/New_York';
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'Monday' => '9:00 AM - 5:00 PM',
            'Tuesday' => '09:00 - 17:00',
            'Wednesday' => '09:00 - 17:00',
            'Thursday' => '09:00 - 17:00',
            'Friday' => '09:00 - 17:00',
            'Saturday' => 'Closed',
            'Sunday' => 'Closed',
        ]);
    }

    public function testAnInstantIsJudgedOnTheCompanyClock(): void
    {
        $hours = new BusinessHours($this->company);

        // Wednesday 2026-01-07: 14:00 UTC is 09:00 in New York, 22:30 UTC is 17:30.
        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-07 14:00:00', 'UTC')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 22:30:00', 'UTC')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-10 16:00:00', 'UTC')), 'Saturday is closed');
    }

    public function testTwelveHourTimesAreRead(): void
    {
        $hours = new BusinessHours($this->company);

        // Monday 2026-01-05 16:30 in New York is inside "9:00 AM - 5:00 PM".
        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-05 16:30:00', 'America/New_York')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-05 17:30:00', 'America/New_York')));
    }

    public function testAHolidayClosesUnlessTheCompanyWorksIt(): void
    {
        // Thursday 2026-11-26 is Thanksgiving.
        $thanksgivingNoon = Carbon::parse('2026-11-26 12:00:00', 'America/New_York');

        $this->assertFalse(new BusinessHours($this->company)->isOpenAt($thanksgivingNoon));
        $this->assertTrue(new BusinessHours($this->company)->isOpenAt($thanksgivingNoon, honourHolidays: false));

        $this->company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Thanksgiving Day']);
        $this->assertTrue(new BusinessHours($this->company)->isOpenAt($thanksgivingNoon));
    }

    public function testTheAiGateClosesOnAHolidayUnlessTheCompanyWorksIt(): void
    {
        // Thursday 2026-11-26 is Thanksgiving, Thursday 2026-12-24 is Christmas Eve.
        $thanksgivingNoon = Carbon::parse('2026-11-26 12:00:00', 'America/New_York');
        $christmasEveNoon = Carbon::parse('2026-12-24 12:00:00', 'America/New_York');

        $this->assertFalse($this->company->isWithinWorkingHours($thanksgivingNoon));
        $this->assertFalse($this->company->isWithinWorkingHours($christmasEveNoon));

        $this->company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Thanksgiving Day']);

        $this->assertTrue($this->company->isWithinWorkingHours($thanksgivingNoon));
        $this->assertFalse($this->company->isWithinWorkingHours($christmasEveNoon));
    }

    public function testTheToolNamesTheTimezoneItsTimesAreIn(): void
    {
        $this->company->timezone = 'UTC +1';
        $this->company->saveOrFail();

        $result = $this->withTenant(new NeuronCompanyWorkHoursTool())->__invoke($this->company->getId());

        $this->assertSame('UTC', $result['company_timezone']);
    }

    public function testWorkingDaysNarrowTheWeek(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_DAYS->value, ['monday', 'tuesday']);

        $hours = new BusinessHours($this->company);

        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-06 12:00:00', 'America/New_York')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 12:00:00', 'America/New_York')));
    }

    public function testOneWindowForEveryDay(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'opens_at_local' => '08:00',
            'closes_at_local' => '20:00',
        ]);

        $hours = new BusinessHours($this->company);

        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-10 19:00:00', 'America/New_York')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-10 07:59:00', 'America/New_York')));
    }

    public function testAShortWeeklyMapKeepsItsClosedDays(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'Monday' => '09:00 - 17:00',
            'Sunday' => 'closed',
        ]);

        $hours = new BusinessHours($this->company);

        // Sunday 2026-01-11 and Tuesday 2026-01-13 at noon in New York.
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-11 17:00:00', 'UTC')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-13 17:00:00', 'UTC')));
        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-12 17:00:00', 'UTC')));
    }

    public function testASettingWithNoHoursIsNoSchedule(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, ['timezone' => 'UTC']);

        $hours = new BusinessHours($this->company);

        $this->assertFalse($hours->hasSchedule());
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 17:00:00', 'UTC')));
    }

    public function testAWindowPastMidnightIsOpenOnBothSidesOfIt(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'opens_at_local' => '22:00',
            'closes_at_local' => '02:00',
        ]);

        $hours = new BusinessHours($this->company);

        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-07 23:00:00', 'America/New_York')));
        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-08 01:30:00', 'America/New_York')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 12:00:00', 'America/New_York')));
    }

    public function testAfterMidnightTheStatusShowsTheWindowStillOpen(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'Monday' => '22:00 - 02:00',
            'Tuesday' => 'closed',
        ]);

        // Tuesday 2026-01-06 01:00 is inside Monday night's window; Tuesday itself has no hours.
        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-01-06 01:00:00', 'America/New_York')
        );

        $this->assertSame('work_hours', $status['status']);
        $this->assertSame('22:00', $status['opens_at_local']);
        $this->assertSame('02:00', $status['closes_at_local']);
    }

    public function testAWindowPastMidnightClosesOnTimeAfterTheClocksSpringForward(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'opens_at_local' => '22:00',
            'closes_at_local' => '02:00',
        ]);

        $hours = new BusinessHours($this->company);

        // New York skips 02:00 on Sunday 2026-03-08; Sunday night's window still ends Monday 02:00.
        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-03-09 01:30:00', 'America/New_York')));
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-03-09 02:30:00', 'America/New_York')));
    }

    public function testAnUnreadableTimeClosesTheDayInsteadOfThrowing(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'opens_at_local' => '09:00',
            'closes_at_local' => '17:00 invalid-time',
        ]);

        $hours = new BusinessHours($this->company);

        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 12:00:00', 'America/New_York')));
        $status = $hours->statusAt(Carbon::parse('2026-01-07 12:00:00', 'America/New_York'));
        $this->assertSame('', $status['closes_at_local']);
    }

    public function testNoScheduleIsNeverOpen(): void
    {
        $company = Companies::factory()->create();
        $hours = new BusinessHours($company);

        $this->assertFalse($hours->hasSchedule());
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 12:00:00', 'UTC')));
    }

    public function testTheFallbackTimezoneIsUsedWhenTheCompanyHasNone(): void
    {
        $this->company->timezone = null;

        $this->assertSame('UTC', new BusinessHours($this->company)->timezone());
        $this->assertSame('America/Chicago', new BusinessHours($this->company, 'America/Chicago')->timezone());
    }

    public function testNextOpenSkipsTheWeekend(): void
    {
        $friday = Carbon::parse('2026-01-09 18:00:00', 'America/New_York');

        $next = new BusinessHours($this->company)->nextOpenAfter($friday);

        $this->assertSame('2026-01-12 09:00', $next->format('Y-m-d H:i'));
    }

    public function testBeforeOpeningTheStatusSaysItOpensLaterToday(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'Saturday' => '08:00 - 16:00',
            'Sunday' => 'Closed',
        ]);

        // Saturday 2026-01-10 06:56 in New York, an hour before opening.
        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-01-10 06:56:00', 'America/New_York')
        );

        $this->assertSame('after_hours', $status['status']);
        $this->assertTrue($status['opens_later_today']);
        $this->assertSame('today, Saturday 10th at 08:00 AM', $status['next_open_human']);
    }

    public function testAfterClosingTheNextOpeningIsNotToday(): void
    {
        // Thursday 2026-01-08 18:00 in New York, after a 09:00 - 17:00 day.
        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-01-08 18:00:00', 'America/New_York')
        );

        $this->assertSame('after_hours', $status['status']);
        $this->assertFalse($status['opens_later_today']);
        $this->assertSame('tomorrow, Friday 9th at 09:00 AM', $status['next_open_human']);
    }

    public function testWhileOpenItDoesNotOpenLaterToday(): void
    {
        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-01-07 12:00:00', 'America/New_York')
        );

        $this->assertSame('work_hours', $status['status']);
        $this->assertFalse($status['opens_later_today']);
    }

    public function testIsOpenOnFollowsTheWeeklyHours(): void
    {
        $hours = new BusinessHours($this->company);

        $this->assertTrue($hours->isOpenOn(Carbon::parse('2026-01-07 05:00:00', 'America/New_York')));
        $this->assertFalse(
            $hours->isOpenOn(Carbon::parse('2026-01-10 12:00:00', 'America/New_York')),
            'Saturday is closed'
        );
    }

    public function testWithNoHoursSetIsOpenOnStillFollowsTheWorkingDays(): void
    {
        $company = Companies::factory()->create();
        $company->timezone = 'America/New_York';
        $company->set(ConfigurationEnum::WORKING_DAYS->value, ['monday']);

        $hours = new BusinessHours($company);

        $this->assertTrue($hours->isOpenOn(Carbon::parse('2026-01-05 12:00:00', 'America/New_York')));
        $this->assertFalse($hours->isOpenOn(Carbon::parse('2026-01-11 12:00:00', 'America/New_York')));
    }

    public function testWithNoOpeningFoundTheNextOpeningIsNotCalledToday(): void
    {
        $status = new BusinessHours(Companies::factory()->create())->statusAt(
            Carbon::parse('2026-01-07 12:00:00', 'UTC')
        );

        $this->assertFalse($status['opens_later_today']);
        $this->assertStringStartsNotWith('today, ', $status['next_open_human']);
    }

    public function testAClosedDateClosesAnOrdinaryWorkingDay(): void
    {
        // Wednesday 2026-01-07 is an ordinary 09:00 - 17:00 day.
        $noon = Carbon::parse('2026-01-07 12:00:00', 'America/New_York');
        $this->assertTrue($this->company->isWithinWorkingHours($noon));

        $this->closeOn('2026-01-07', 'Inventory count');

        $hours = new BusinessHours($this->company);

        $this->assertFalse($hours->isOpenAt($noon));
        $this->assertFalse($hours->isOpenAt($noon, honourHolidays: false), 'a closed date is not a holiday to skip');
        $this->assertFalse($hours->isOpenOn($noon));
        $this->assertFalse($this->company->isWithinWorkingHours($noon), 'the AI gates read it as after hours');
        $this->assertTrue($hours->isOpenAt(Carbon::parse('2026-01-08 12:00:00', 'America/New_York')));
        $this->assertTrue(
            $hours->isOpenAt(Carbon::parse('2026-01-14 12:00:00', 'America/New_York')),
            'the next Wednesday keeps its hours'
        );
    }

    public function testAClosedDateIsTheCompanysDateNotTheServers(): void
    {
        $this->closeOn('2026-01-07');

        $hours = new BusinessHours($this->company);

        // 2026-01-08 02:00 UTC is still Wednesday the 7th at 21:00 in New York.
        $this->assertTrue($hours->isClosedDate(Carbon::parse('2026-01-08 02:00:00', 'UTC')));
        $this->assertFalse($hours->isClosedDate(Carbon::parse('2026-01-08 14:00:00', 'UTC')));
    }

    public function testOnAClosedDateTheStatusTellsTheAgentTheWholeDayIsClosed(): void
    {
        $this->closeOn('2026-01-07', 'Inventory count');

        // 10:00, inside what would be the day's 09:00 - 17:00.
        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-01-07 10:00:00', 'America/New_York')
        );

        $this->assertSame('after_hours', $status['status']);
        $this->assertTrue($status['closed_today']);
        $this->assertSame('Inventory count', $status['closed_reason']);
        $this->assertFalse($status['opens_later_today']);
        $this->assertSame('', $status['opens_at_local'], 'the usual hours would read as open until five');
        $this->assertSame('', $status['closes_at_local']);
        $this->assertSame('tomorrow, Thursday 8th at 09:00 AM', $status['next_open_human']);
    }

    public function testBeforeOpeningOnAClosedDateItDoesNotOpenLaterToday(): void
    {
        $this->closeOn('2026-01-07');

        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-01-07 07:00:00', 'America/New_York')
        );

        $this->assertFalse($status['opens_later_today']);
        $this->assertTrue($status['closed_today']);
        $this->assertSame('Closed for the day', $status['closed_reason'], 'an unnamed closed date still has a reason');
    }

    public function testTheNextOpeningSkipsAClosedDate(): void
    {
        $this->closeOn('2026-01-08');

        // Wednesday 2026-01-07 18:00, after closing: Thursday is closed, so Friday is next.
        $next = new BusinessHours($this->company)->nextOpenAfter(
            Carbon::parse('2026-01-07 18:00:00', 'America/New_York')
        );

        $this->assertSame('2026-01-09 09:00', $next->format('Y-m-d H:i'));
    }

    public function testAClosedDateShutsItsOwnWindowNotTheNightShiftAlreadyRunning(): void
    {
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'opens_at_local' => '22:00',
            'closes_at_local' => '02:00',
        ]);
        $this->closeOn('2026-01-07');

        $hours = new BusinessHours($this->company);

        $this->assertTrue(
            $hours->isOpenAt(Carbon::parse('2026-01-07 01:00:00', 'America/New_York')),
            'the window opened on the 6th'
        );
        $this->assertFalse($hours->isOpenAt(Carbon::parse('2026-01-07 23:00:00', 'America/New_York')));
        $this->assertFalse(
            $hours->isOpenAt(Carbon::parse('2026-01-08 01:00:00', 'America/New_York')),
            'the window of the closed 7th never opened'
        );
    }

    public function testAClosedDateWinsOverAWorkingHoliday(): void
    {
        // Thursday 2026-11-26 is Thanksgiving, which this company works.
        $this->company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Thanksgiving Day']);
        $this->closeOn('2026-11-26', 'Closed this Thanksgiving');

        $status = new BusinessHours($this->company)->statusAt(
            Carbon::parse('2026-11-26 12:00:00', 'America/New_York')
        );

        $this->assertSame('after_hours', $status['status']);
        $this->assertSame('Closed this Thanksgiving', $status['closed_reason']);
    }

    public function testOnlyAFullDayWithAReadableDateCloses(): void
    {
        $this->company->set(ConfigurationEnum::SPECIAL_DAYS->value, [
            ['date' => '2026-01-05', 'type' => SpecialDayTypeEnum::HALF_DAY->value, 'name' => 'Half day'],
            ['date' => '01/06/2026', 'type' => SpecialDayTypeEnum::FULL_DAY->value],
            ['date' => '', 'type' => SpecialDayTypeEnum::FULL_DAY->value],
            ['date' => '2026-02-30', 'type' => SpecialDayTypeEnum::FULL_DAY->value],
            ['date' => '2026-01-08'],
            ['date' => '2026-01-09', 'type' => 'Full_Day'],
            ['date' => ['2026-01-09'], 'type' => SpecialDayTypeEnum::FULL_DAY->value],
            'not an entry',
        ]);

        $hours = new BusinessHours($this->company);

        foreach (['2026-01-05', '2026-01-06', '2026-01-07', '2026-01-08', '2026-01-09'] as $date) {
            $this->assertTrue($hours->isOpenAt(Carbon::parse($date . ' 12:00:00', 'America/New_York')), $date);
        }

        $this->assertSame([], $hours->closedDatesFrom(Carbon::parse('2026-01-01 12:00:00', 'America/New_York')));
    }

    public function testAHolidayAndADayOffTheScheduleAreClosedTodayToo(): void
    {
        $hours = new BusinessHours($this->company);

        $thanksgiving = $hours->statusAt(Carbon::parse('2026-11-26 12:00:00', 'America/New_York'));
        $this->assertTrue($thanksgiving['closed_today']);
        $this->assertSame('Thanksgiving Day', $thanksgiving['closed_reason']);

        $saturday = $hours->statusAt(Carbon::parse('2026-01-10 12:00:00', 'America/New_York'));
        $this->assertTrue($saturday['closed_today']);
        $this->assertSame('Not a working day', $saturday['closed_reason']);
    }

    public function testAnOpenDayIsNotClosedTodayBeforeOrAfterItsHours(): void
    {
        $hours = new BusinessHours($this->company);

        foreach (['07:00:00', '12:00:00', '18:00:00'] as $time) {
            $status = $hours->statusAt(Carbon::parse('2026-01-07 ' . $time, 'America/New_York'));

            $this->assertFalse($status['closed_today'], $time);
            $this->assertNull($status['closed_reason'], $time);
        }
    }

    public function testTheToolsTellTheAgentAboutTheClosedDate(): void
    {
        $this->company->saveOrFail();
        $this->closeOn('2026-01-07', 'Inventory count');
        $this->closeOn('2026-01-02', 'Already gone');
        Carbon::setTestNow(Carbon::parse('2026-01-07 10:00:00', 'America/New_York'));

        try {
            $workHours = $this->withTenant(new NeuronCompanyWorkHoursTool())->__invoke($this->company->getId());
            $information = $this->withTenant(new CompanyInformationTool())->__invoke($this->company->getId());
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('after_hours', $workHours['status']);
        $this->assertTrue($workHours['closed_today']);
        $this->assertSame('Inventory count', $workHours['closed_reason']);

        $this->assertSame('after_hours', $information['work_schedule']['status']);
        $this->assertTrue($information['work_schedule']['closed_today']);
        $this->assertSame('Inventory count', $information['work_schedule']['closed_reason']);
        $this->assertSame(
            [['date' => '2026-01-07', 'name' => 'Inventory count']],
            $information['work_schedule']['closed_dates'],
            'past closed dates are left out'
        );
    }

    public function testTheHolidayCalendarShowsAWorkedHolidayTheCompanyClosedAsClosed(): void
    {
        $this->company->saveOrFail();
        $this->company->set(ConfigurationEnum::WORKING_HOLIDAY_DAYS->value, ['Thanksgiving Day', 'Christmas Eve']);
        $this->closeOn('2026-11-26');
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'America/New_York'));

        try {
            $holidays = $this->withTenant(new CompanyInformationTool())->__invoke($this->company->getId())['holidays'];
        } finally {
            Carbon::setTestNow();
        }

        $this->assertFalse($holidays['today']['company_open']);
        $this->assertTrue(
            collect($holidays['calendar'])->firstWhere('name', 'Christmas Eve')['company_observes_as_working_day'],
            'the other worked holiday stays open'
        );
    }

    public function testTheCompanyToolsAnswerOnlyForTheAgentsCompany(): void
    {
        $this->company->saveOrFail();
        $other = Companies::factory()->create();

        foreach ([new NeuronCompanyWorkHoursTool(), new CompanyInformationTool()] as $tool) {
            $this->assertSame('error', $this->withTenant($tool)->__invoke($other->getId())['status']);
        }

        foreach ([new NeuronCompanyWorkHoursTool(), new CompanyInformationTool()] as $tool) {
            $this->assertSame('no_tenant_context', $tool->__invoke($this->company->getId())['reason']);
        }
    }

    private function withTenant(
        NeuronCompanyWorkHoursTool|CompanyInformationTool $tool
    ): NeuronCompanyWorkHoursTool|CompanyInformationTool {
        return $tool->withContext(app(Apps::class), $this->company, auth()->user());
    }

    private function closeOn(string $date, ?string $name = null): void
    {
        $specialDays = $this->company->get(ConfigurationEnum::SPECIAL_DAYS->value) ?? [];
        $specialDays[] = array_filter([
            'date' => $date,
            'type' => SpecialDayTypeEnum::FULL_DAY->value,
            'name' => $name,
        ]);

        $this->company->set(ConfigurationEnum::SPECIAL_DAYS->value, $specialDays);
    }
}
