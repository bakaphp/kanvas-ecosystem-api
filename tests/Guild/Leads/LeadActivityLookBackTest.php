<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityKindEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FillsLeadActivity;
use Tests\Concerns\SeedsLeadActivitySources;
use Tests\TestCase;

/**
 * The look-back fill: it is 12:00 UTC and the window opens at 11:40. Each test changes something
 * inside the window and checks the row it should have reached, including rows of sources that are
 * themselves older than the window.
 */
final class LeadActivityLookBackTest extends TestCase
{
    use DatabaseTransactions;
    use FillsLeadActivity;
    use SeedsLeadActivitySources;

    private const string BEFORE_THE_WINDOW = '2026-12-18 15:00:00';
    private const string IN_THE_WINDOW = '2026-12-20 11:50:00';

    protected $connectionsToTransact = [
        null,
        'ecosystem',
        'crm',
        'social',
        'workflow',
        'event',
        'action_engine',
        'intelligence',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
        $this->seedDealer();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearLeadActivity();

        parent::tearDown();
    }

    public function testOnlyWhatHappenedInTheWindowIsWritten(): void
    {
        $lead = $this->settledLead();
        $this->send($lead, $this->sms, self::BEFORE_THE_WINDOW);
        $recent = $this->send($lead, $this->sms, self::IN_THE_WINDOW);

        $this->lookBack();

        $this->assertSame(
            [LeadActivityKindEnum::AI_MESSAGE->activityId($recent->getId())],
            array_keys($this->leadActivityRows($this->kanvasApp, $this->company))
        );
    }

    public function testADeliveryOutcomeThatArrivedInTheWindowReachesItsOlderSend(): void
    {
        $send = $this->send($this->settledLead(), $this->email, self::BEFORE_THE_WINDOW);
        $delivery = $this->delivery($send, DeliveryStatusEnum::ACCEPTED->value);
        $this->fillLeadActivity($this->kanvasApp, $this->company);
        $this->assertEquals(0, $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send)->delivered);

        $delivery->forceFill([
            'status' => DeliveryStatusEnum::DELIVERED->value,
            'delivered_at' => Carbon::now(),
            'opened_at' => Carbon::now(),
        ])->saveOrFail();
        $this->lookBack();

        $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send);
        $this->assertEquals([1, 1], [$row->delivered, $row->opened]);
    }

    public function testACustomerMessageAnsweredInTheWindowGetsItsWait(): void
    {
        $covering = $this->createUser();
        $lead = $this->settledLead();
        $inbound = $this->send(
            $lead,
            $this->sms,
            '2026-12-20 09:00:00',
            reply: 'Is it available?'
        );
        $this->fillLeadActivity($this->kanvasApp, $this->company);
        $this->assertNull($this->activityRow(LeadActivityKindEnum::CUSTOMER_REPLY, $inbound)->response_seconds);

        $reply = $this->send(
            $lead,
            $this->sms,
            self::IN_THE_WINDOW,
            from: $covering
        );
        $this->answer($inbound, $reply);
        $this->lookBack();

        $row = $this->activityRow(LeadActivityKindEnum::CUSTOMER_REPLY, $inbound);
        $this->assertEquals(10200, $row->response_seconds, '09:00 to 11:50');
        $this->assertEquals($covering->getId(), $row->response_rep_id);
    }

    public function testALeadChangedInTheWindowRewritesTheRowsThatCopiedIt(): void
    {
        $newOwner = $this->createUser();
        $lead = $this->settledLead();
        $send = $this->send($lead, $this->sms, self::BEFORE_THE_WINDOW);
        $this->fillLeadActivity($this->kanvasApp, $this->company);

        Lead::query()->whereKey($lead->getId())->update(['leads_owner_id' => $newOwner->getId()]);
        $this->lookBack();

        $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send);
        $this->assertEquals([$newOwner->getId(), $newOwner->getId()], [$row->owner_id, $row->rep_id]);
        $this->assertEquals(
            $newOwner->getId(),
            $this->activityRow(LeadActivityKindEnum::LEAD_CREATED, $lead)->owner_id
        );

        Lead::query()->whereKey($lead->getId())->update(['is_test' => true]);
        $this->lookBack();

        $this->assertEquals(1, $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send)->is_test);
        $this->assertEquals(1, $this->activityRow(LeadActivityKindEnum::LEAD_CREATED, $lead)->is_test);
    }

    public function testASaleInTheWindowGetsItsRowAndAReopenedLeadLosesIt(): void
    {
        $sold = LeadStatus::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'name' => 'Sold',
            'is_default' => 0,
        ]);
        $lead = $this->settledLead();
        $this->send($lead, $this->sms, self::BEFORE_THE_WINDOW);
        $this->fillLeadActivity($this->kanvasApp, $this->company);

        Lead::query()->whereKey($lead->getId())->update([
            'leads_status_id' => $sold->getId(),
            'closed_at' => Carbon::now(),
        ]);
        $this->lookBack();

        $row = $this->activityRow(LeadActivityKindEnum::LEAD_SOLD, $lead);
        $this->assertEquals([$lead->getId(), 1], [$row->lead_id, $row->assisted_by_ai]);

        Lead::query()->whereKey($lead->getId())->update(['leads_status_id' => 0, 'closed_at' => null]);
        $this->lookBack();

        $row = $this->activityRow(LeadActivityKindEnum::LEAD_SOLD, $lead);
        $this->assertNull($row->lead_id, 'the row stays, with no lead, so no number counts it');
        $this->assertNull($row->assisted_by_ai);
    }

    public function testNothingIsRemovedAndAMessageDeletedInTheWindowLosesItsLead(): void
    {
        $lead = $this->settledLead();
        $older = $this->send($lead, $this->sms, self::BEFORE_THE_WINDOW);
        $recent = $this->send($lead, $this->sms, self::IN_THE_WINDOW);
        $this->fillLeadActivity($this->kanvasApp, $this->company);
        $written = count($this->leadActivityRows($this->kanvasApp, $this->company));

        Message::query()->whereKey($recent->getId())->update(['is_deleted' => 1]);
        $this->lookBack();

        $this->assertCount($written, $this->leadActivityRows($this->kanvasApp, $this->company));
        $this->assertNull($this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $recent)->lead_id);
        $this->assertEquals($lead->getId(), $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $older)->lead_id);
    }

    /**
     * The scheduled run builds rows only for the companies a source names for the window.
     */
    #[DataProvider('sourcesTheWindowCanTouch')]
    public function testACompanyIsVisitedOnceASourceChangesInTheWindow(string $source): void
    {
        $lead = $this->settledLead();
        $older = $this->send($lead, $this->email, self::BEFORE_THE_WINDOW);
        Lead::query()->toBase()->where('id', $lead->getId())->update(['updated_at' => '2026-12-15 14:00:00']);

        $this->assertNotContains($this->company->getId(), $this->companiesTheLookBackVisits());

        match ($source) {
            'message' => $this->send($lead, $this->sms, self::IN_THE_WINDOW),
            'booking' => $this->aiBooking($lead, self::IN_THE_WINDOW),
            'handoff' => $this->handoff($lead, self::IN_THE_WINDOW),
            'lead' => Lead::query()->whereKey($lead->getId())->update(['leads_sources_id' => 7]),
            'outcome' => $this->delivery($older, DeliveryStatusEnum::DELIVERED->value),
        };

        $this->assertContains($this->company->getId(), $this->companiesTheLookBackVisits());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sourcesTheWindowCanTouch(): array
    {
        return [
            'a message' => ['message'],
            'an AI booking' => ['booking'],
            'a handoff' => ['handoff'],
            'a changed lead' => ['lead'],
            'a late delivery outcome' => ['outcome'],
        ];
    }

    /**
     * @return list<int>
     */
    private function companiesTheLookBackVisits(): array
    {
        return new LeadActivityDefinition()->companiesSince($this->kanvasApp, Carbon::now()->subMinutes(20));
    }

    private function lookBack(): void
    {
        $this->fillLeadActivitySince($this->kanvasApp, $this->company, Carbon::now()->subMinutes(20));
    }

    /**
     * A lead last touched long before the window, so only what a test changes brings it back in.
     */
    private function settledLead(): Lead
    {
        $lead = $this->lead('2026-12-15 14:00:00');
        Lead::query()->toBase()->where('id', $lead->getId())->update(['updated_at' => '2026-12-15 14:00:00']);

        return $lead->refresh();
    }
}
