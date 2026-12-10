<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Notifications\Templates\EngagementNotification;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class CustomerEngagementWorkHoursTest extends TestCase
{
    private const string TIMEZONE = 'America/Chicago';
    private const string OPEN = '2026-06-10 12:00:00';
    private const string CLOSED = '2026-06-10 22:00:00';

    public function testACustomerMessageDuringOpeningHoursIsAnnounced(): void
    {
        $owner = Users::factory()->create();
        $lead = $this->makeLead($owner);
        Carbon::setTestNow(Carbon::parse(self::OPEN, self::TIMEZONE));
        Notification::fake();

        $result = new NotifyLeadStakeholdersService($lead)->onCustomerEngagement($this->messageFor($lead));

        Notification::assertSentTo($owner, EngagementNotification::class);
        $this->assertContains($owner->getId(), $result['manager_ids']);
    }

    public function testACustomerMessageAfterClosingIsNotAnnouncedByDefault(): void
    {
        $lead = $this->makeLead(Users::factory()->create());
        Carbon::setTestNow(Carbon::parse(self::CLOSED, self::TIMEZONE));
        Notification::fake();

        $result = new NotifyLeadStakeholdersService($lead)->onCustomerEngagement($this->messageFor($lead));

        $this->assertSame(['skipped' => 'outside_work_hours'], $result);
        Notification::assertNothingSent();
        $this->assertNull($lead->get(NotifyLeadStakeholdersService::LAST_MANAGER_NOTIFICATION_AT));
    }

    public function testACompanyThatAsksForAfterHoursAlertsGetsThemAfterClosing(): void
    {
        $owner = Users::factory()->create();
        $lead = $this->makeLead($owner);
        $lead->company->set(NotifyLeadStakeholdersService::NOTIFY_AFTER_HOURS, 1);
        Carbon::setTestNow(Carbon::parse(self::CLOSED, self::TIMEZONE));
        Notification::fake();

        $result = new NotifyLeadStakeholdersService($lead)->onCustomerEngagement($this->messageFor($lead));

        Notification::assertSentTo($owner, EngagementNotification::class);
        $this->assertContains($owner->getId(), $result['manager_ids']);
    }

    public function testAfterHoursAlertsStillNeedInboundAlertsTurnedOn(): void
    {
        $lead = $this->makeLead(Users::factory()->create());
        $lead->company->set(NotifyLeadStakeholdersService::NOTIFY_ON_INBOUND, 0);
        $lead->company->set(NotifyLeadStakeholdersService::NOTIFY_AFTER_HOURS, 1);
        Carbon::setTestNow(Carbon::parse(self::CLOSED, self::TIMEZONE));
        Notification::fake();

        $result = new NotifyLeadStakeholdersService($lead)->onCustomerEngagement($this->messageFor($lead));

        $this->assertSame(['skipped' => 'inbound_notifications_disabled'], $result);
        Notification::assertNothingSent();
    }

    /**
     * Its own company: settings are written to Redis, which no transaction rolls back, so the shared
     * test company would carry them into every other test.
     */
    private function makeLead(Users $owner): Lead
    {
        $company = Companies::factory()->create(['timezone' => self::TIMEZONE]);
        $company->set(NotifyLeadStakeholdersService::NOTIFY_ON_INBOUND, 1);
        $company->set(
            ConfigurationEnum::WORKING_HOURS->value,
            array_fill_keys(
                ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
                '09:00 - 18:00'
            )
        );

        return Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create(['leads_owner_id' => $owner->getId()]);
    }

    private function messageFor(Lead $lead): Message
    {
        return Message::factory()
            ->withCompanyId($lead->companies_id)
            ->create();
    }
}
