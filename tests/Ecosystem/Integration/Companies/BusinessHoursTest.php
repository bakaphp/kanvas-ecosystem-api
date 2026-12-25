<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Companies;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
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

        $result = new NeuronCompanyWorkHoursTool()->__invoke($this->company->getId());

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
}
