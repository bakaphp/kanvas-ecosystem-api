<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use Illuminate\Database\Eloquent\Model;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Notification;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCaseUnit;

/**
 * The mobile app (jitsubai onesignal-connect.ts) opens a lead from a push tap using
 * additionalData.people_id (required), branch_id and lead_name. A lead push without people_id
 * is a silent no-op for the user, so the base notification adds them for any lead entity.
 */
final class LeadPushDeepLinkDataTest extends TestCaseUnit
{
    private function makeLead(): Lead
    {
        $people = new People();
        $people->forceFill(['id' => 924616]);
        $people->name = 'John Mitchell';

        $lead = new Lead();
        $lead->forceFill([
            'id' => 853493,
            'people_id' => 924616,
            'companies_branches_id' => 11927,
            'apps_id' => 1,
            'companies_id' => 2,
        ]);
        $lead->setRelation('people', $people);
        $lead->setRelation('app', new Apps());
        $lead->setRelation('company', new Companies());

        return $lead;
    }

    /**
     * The real base class with the entity and data a subclass constructor would have set; the
     * constructor itself needs the database (system_modules lookup).
     */
    private function makeNotification(Model $entity, array $data): Notification
    {
        $notification = new ReflectionClass(Notification::class)->newInstanceWithoutConstructor();

        foreach (['entity' => $entity, 'data' => $data] as $property => $value) {
            new ReflectionProperty(Notification::class, $property)->setValue($notification, $value);
        }

        return $notification;
    }

    private function assertOpensLead(array $data): void
    {
        $this->assertSame(924616, $data['people_id']);
        $this->assertSame(853493, $data['lead_id']);
        $this->assertSame(11927, $data['branch_id']);
        $this->assertSame('John Mitchell', $data['lead_name']);
    }

    public function testLeadExposesTheKeysTheMobileAppReads(): void
    {
        $this->assertOpensLead($this->makeLead()->pushDeepLinkData());
    }

    public function testPushPayloadOfALeadEntityCarriesTheLeadKeys(): void
    {
        $notification = $this->makeNotification($this->makeLead(), ['message' => 'Call back']);

        $this->assertOpensLead($notification->getPushData());
        $this->assertSame('Call back', $notification->getPushData()['message']);
    }

    public function testPushPayloadOfAnEngagementCarriesItsLeadKeys(): void
    {
        $engagement = new Engagement();
        $engagement->setRelation('lead', $this->makeLead());

        $notification = $this->makeNotification($engagement, [
            'messageText' => 'John Mitchell submitted the ID Verification that you shared today.',
            'action' => 'ID Verification',
        ]);

        $this->assertOpensLead($notification->getPushData());
        $this->assertSame('ID Verification', $notification->getPushData()['action']);
    }

    public function testNotificationKeysWinOverTheEntityKeys(): void
    {
        $notification = $this->makeNotification($this->makeLead(), ['lead_name' => 'Override']);

        $this->assertSame('Override', $notification->getPushData()['lead_name']);
        $this->assertSame(924616, $notification->getPushData()['people_id']);
    }

    public function testEntitiesWithoutALeadAddNothing(): void
    {
        $engagement = new Engagement();
        $engagement->setRelation('lead', null);

        $this->assertSame(['message' => 'hi'], $this->makeNotification($engagement, ['message' => 'hi'])->getPushData());
        $this->assertSame(['message' => 'hi'], $this->makeNotification(new Deal(), ['message' => 'hi'])->getPushData());
    }
}
