<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Analytics\AiOperations\AiOperationsCohorts;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AnalyticsBucketEnum;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityKindEnum;
use Kanvas\Analytics\Reporting\Services\ReportRefreshService;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Social\Messages\Models\Message;
use Tests\Concerns\FillsLeadActivity;
use Tests\Concerns\SeedsLeadActivitySources;
use Tests\TestCase;

/**
 * What one fill of the lead activity table writes for a New York dealer open 09:00–17:00 on
 * weekdays. The dashboard's numbers over these rows are in AiOperationsOverviewTest.
 */
final class LeadActivityDefinitionTest extends TestCase
{
    use DatabaseTransactions;
    use FillsLeadActivity;
    use SeedsLeadActivitySources;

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

    public function testAnAiSendCarriesItsLeadItsChannelAndItsDeliveryOutcome(): void
    {
        $lead = $this->lead('2026-12-15 14:00:00');
        $opened = $this->send($lead, $this->email, '2026-12-15 15:00:00');
        $this->delivered($opened, opened: true);
        $bounced = $this->send($lead, $this->email, '2026-12-16 15:00:00');
        $this->bounced($bounced);
        $unrecorded = $this->send($lead, $this->sms, '2026-12-17 03:00:00');

        $this->fillLeadActivity($this->kanvasApp, $this->company);

        $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $opened->getId());
        $this->assertSame('ai_message', $row->kind);
        $this->assertSame('2026-12-15 15:00:00', $row->occurred_at);
        $this->assertSame('2026-12-15 14:00:00', $row->lead_created_at);
        $this->assertEquals(
            [$lead->getId(), $lead->people_id, $this->rep->getId(), 0, 0],
            [$row->lead_id, $row->people_id, $row->owner_id, $row->source_id, $row->is_test]
        );
        $this->assertSame('email', $row->channel);
        $this->assertEquals([1, 1, 1, 0, 0], $this->outcome($row));
        $this->assertEquals(1, $row->during_hours, '15:00 UTC on a Tuesday is 10:00 in New York');

        $this->assertEquals([1, 0, 0, 1, 1], $this->outcome($this->activityRow(
            LeadActivityKindEnum::AI_MESSAGE,
            $bounced->getId()
        )));

        $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $unrecorded->getId());
        $this->assertSame('messaging', $row->channel);
        $this->assertEquals([0, 0, 0, 0, 0], $this->outcome($row), 'a send the ledger never saw is not a failure');
        $this->assertEquals(0, $row->during_hours, '03:00 UTC is 22:00 the evening before in New York');
    }

    public function testAMessageWithNoLinkGoesToThePersonsLeadOpenAtTheTime(): void
    {
        $older = $this->lead('2026-11-20 14:00:00');
        $newer = $this->lead('2026-12-15 14:00:00');
        Lead::query()->whereKey($newer->getId())->update(['people_id' => $older->people_id]);
        $newer->refresh();

        $before = $this->send(
            $older,
            $this->sms,
            '2026-12-01 15:00:00',
            linked: false
        );
        $after = $this->send(
            $older,
            $this->sms,
            '2026-12-16 15:00:00',
            linked: false
        );
        $linked = $this->send($older, $this->sms, '2026-12-17 15:00:00');

        $this->fillLeadActivity($this->kanvasApp, $this->company);

        $leadOf = fn (Message $message): int => (int) $this->activityRow(
            LeadActivityKindEnum::AI_MESSAGE,
            $message->getId()
        )->lead_id;
        $this->assertSame($older->getId(), $leadOf($before));
        $this->assertSame($newer->getId(), $leadOf($after), 'the newer lead was open by then');
        $this->assertSame($older->getId(), $leadOf($linked), 'the link names the lead, whatever came later');
    }

    public function testAMessageOnATestLeadIsMarkedAndNeverHandedToASiblingLead(): void
    {
        $real = $this->lead('2026-11-20 14:00:00');
        $test = $this->lead('2026-12-15 14:00:00');
        Lead::query()->whereKey($test->getId())->update(['is_test' => true, 'people_id' => $real->people_id]);

        $send = $this->send(
            $real,
            $this->sms,
            '2026-12-16 15:00:00',
            linked: false
        );

        $this->fillLeadActivity($this->kanvasApp, $this->company);

        $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send->getId());
        $this->assertEquals([$test->getId(), 1], [$row->lead_id, $row->is_test]);
    }

    public function testAMessageThatMatchesNoLeadOfTheCompanyKeepsARowWithNoLead(): void
    {
        $lead = $this->lead('2026-12-15 14:00:00');
        $gone = $this->lead('2026-12-15 14:00:00');
        $onDeletedLead = $this->send($gone, $this->sms, '2026-12-16 15:00:00');
        Lead::query()->whereKey($gone->getId())->update(['is_deleted' => 1]);

        $theirs = $this->lead('2026-12-15 14:00:00', $this->otherCompany());
        $linkedAcrossCompanies = $this->send(
            $lead,
            $this->sms,
            '2026-12-16 16:00:00',
            linked: false
        );
        $this->linkToLead($linkedAcrossCompanies, $theirs);

        $this->fillLeadActivity($this->kanvasApp, $this->company);

        foreach ([$onDeletedLead, $linkedAcrossCompanies] as $message) {
            $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $message->getId());
            $this->assertNull($row->lead_id);
            $this->assertNull($row->is_test, 'no is_test = 0, so no lead-scoped number counts it');
        }
    }

    public function testADeletedMessageLosesItsLeadOnTheNextWrite(): void
    {
        $lead = $this->lead('2026-12-15 14:00:00');
        $send = $this->send($lead, $this->sms, '2026-12-16 15:00:00');
        $this->fillLeadActivity($this->kanvasApp, $this->company);
        $activityId = LeadActivityKindEnum::AI_MESSAGE->activityId($send->getId());

        Message::query()->whereKey($send->getId())->update(['is_deleted' => 1]);
        new ReportRefreshService()->refresh(
            new LeadActivityDefinition(),
            $this->kanvasApp,
            $this->company,
            [$activityId]
        );

        $row = $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $send->getId());
        $this->assertSame('ai_message', $row->kind);
        $this->assertNull($row->lead_id);
        $this->assertNull($row->is_test);
        $this->assertNull($row->rep_id);
        $this->assertNull($row->channel);
    }

    public function testMessagesAreCreditedByTheLeaderboardsRule(): void
    {
        $owner = $this->createUser();
        $covering = $this->createUser();
        $lead = $this->lead('2026-12-15 14:00:00', owner: $owner);

        $aiSend = $this->send($lead, $this->sms, '2026-12-15 15:00:00');
        $inbound = $this->send(
            $lead,
            $this->sms,
            '2026-12-15 16:00:00',
            reply: 'Is it available?'
        );
        $repReply = $this->send(
            $lead,
            $this->sms,
            '2026-12-15 16:02:30',
            from: $covering
        );
        $this->answer($inbound, $repReply);
        $unanswered = $this->send(
            $lead,
            $this->sms,
            '2026-12-15 17:00:00',
            reply: 'Hello?'
        );

        $this->fillLeadActivity($this->kanvasApp, $this->company);

        $this->assertEquals(
            $owner->getId(),
            $this->activityRow(LeadActivityKindEnum::AI_MESSAGE, $aiSend->getId())->rep_id,
            'an AI send counts for the lead owner'
        );

        $row = $this->activityRow(LeadActivityKindEnum::REP_MESSAGE, $repReply->getId());
        $this->assertSame('rep_message', $row->kind);
        $this->assertEquals($covering->getId(), $row->rep_id, 'a rep message counts for whoever typed it');
        $this->assertEquals($owner->getId(), $row->owner_id);

        $row = $this->activityRow(LeadActivityKindEnum::CUSTOMER_REPLY, $inbound->getId());
        $this->assertSame('customer_reply', $row->kind);
        $this->assertEquals($owner->getId(), $row->rep_id, 'a customer reply counts for the lead owner');
        $this->assertEquals(150, $row->response_seconds);
        $this->assertEquals($covering->getId(), $row->response_rep_id, 'the wait is the replier\'s');

        $row = $this->activityRow(LeadActivityKindEnum::CUSTOMER_REPLY, $unanswered->getId());
        $this->assertNull($row->response_seconds);
        $this->assertNull($row->response_rep_id);

        $reps = new AiOperationsCohorts(
            app: $this->kanvasApp,
            company: $this->company,
            request: new AnalyticsRequest(
                from: Carbon::parse('2026-12-15', 'UTC')->startOfDay(),
                to: Carbon::parse('2026-12-15', 'UTC')->endOfDay(),
                bucket: AnalyticsBucketEnum::DAY,
                timezone: 'UTC',
            ),
        )->repMessages();
        $this->assertSame(
            ['ai_sent' => 1, 'rep_sent' => 0, 'replies' => 2, 'median_response_seconds' => null],
            $reps[$owner->getId()]
        );
        $this->assertSame(
            ['ai_sent' => 0, 'rep_sent' => 1, 'replies' => 0, 'median_response_seconds' => 150],
            $reps[$covering->getId()]
        );
    }

    public function testAppointmentsHandoffsAndLeadsEachGetTheirRow(): void
    {
        $lead = $this->lead('2026-12-15 14:00:00');
        $testLead = $this->lead('2026-12-15 14:00:00');
        Lead::query()->whereKey($testLead->getId())->update(['is_test' => true]);

        $eventId = $this->aiBooking($lead, '2026-12-18 16:00:00');
        $first = $this->handoff($lead, '2026-12-17 12:00:00', reason: 'price_disclosure');
        $resend = $this->handoff($lead, '2026-12-18 12:00:00', sequence: 2);

        $this->fillLeadActivity($this->kanvasApp, $this->company);

        $row = $this->activityRow(LeadActivityKindEnum::AI_APPOINTMENT, $eventId);
        $this->assertSame('2026-12-18 16:00:00', $row->occurred_at);
        $this->assertEquals([$lead->getId(), 0, 1], [$row->lead_id, $row->is_test, $row->during_hours]);

        $row = $this->activityRow(LeadActivityKindEnum::HANDOFF, $first);
        $this->assertSame('2026-12-17 12:00:00', $row->occurred_at);
        $this->assertEquals(
            [$lead->getId(), 'human', 1, 'price_disclosure'],
            [$row->lead_id, $row->handoff_type, $row->handoff_sequence, $row->reason]
        );
        $this->assertEquals(2, $this->activityRow(LeadActivityKindEnum::HANDOFF, $resend)->handoff_sequence);

        $row = $this->activityRow(LeadActivityKindEnum::LEAD_CREATED, $lead->getId());
        $this->assertSame('2026-12-15 14:00:00', $row->occurred_at);
        $this->assertEquals([$lead->getId(), $this->rep->getId(), 0], [$row->lead_id, $row->owner_id, $row->is_test]);
        $this->assertEquals(1, $this->activityRow(LeadActivityKindEnum::LEAD_CREATED, $testLead->getId())->is_test);
    }

    public function testASoldLeadGetsARowThatSaysWhetherTheAiTalkedToIt(): void
    {
        $sold = LeadStatus::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'name' => 'Sold',
            'is_default' => 0,
        ]);
        $assisted = $this->lead('2026-12-15 14:00:00');
        $this->send($assisted, $this->sms, '2026-12-15 15:00:00');
        $unassisted = $this->lead('2026-12-15 14:00:00');
        $open = $this->lead('2026-12-15 14:00:00');
        $this->send($open, $this->sms, '2026-12-15 15:00:00');

        foreach ([$assisted, $unassisted] as $lead) {
            Lead::query()->whereKey($lead->getId())->update([
                'leads_status_id' => $sold->getId(),
                'closed_at' => Carbon::parse('2026-12-18 18:00:00', 'UTC'),
            ]);
        }

        $this->fillLeadActivity($this->kanvasApp, $this->company);
        $rows = $this->leadActivityRows($this->kanvasApp, $this->company);

        $row = $this->activityRow(LeadActivityKindEnum::LEAD_SOLD, $assisted->getId());
        $this->assertSame('2026-12-18 18:00:00', $row->occurred_at);
        $this->assertEquals([$assisted->getId(), 1], [$row->lead_id, $row->assisted_by_ai]);
        $this->assertEquals(
            0,
            $this->activityRow(LeadActivityKindEnum::LEAD_SOLD, $unassisted->getId())->assisted_by_ai
        );
        $this->assertArrayNotHasKey(LeadActivityKindEnum::LEAD_SOLD->activityId($open->getId()), $rows);
    }

    public function testAnotherCompanysActivityIsWrittenAndReadUnderItsOwnCompanyOnly(): void
    {
        $other = $this->otherCompany();
        $mine = $this->lead('2026-12-15 14:00:00');
        $theirs = $this->lead('2026-12-15 14:00:00', $other);
        $mySend = $this->send($mine, $this->sms, '2026-12-16 15:00:00');
        $theirSend = $this->send(
            $theirs,
            $this->sms,
            '2026-12-16 15:00:00',
            $other
        );

        $theirActivityIds = [
            LeadActivityKindEnum::AI_MESSAGE->activityId($theirSend->getId()),
            LeadActivityKindEnum::LEAD_CREATED->activityId($theirs->getId()),
        ];

        $this->fillLeadActivity($this->kanvasApp, $this->company);
        // Their ids asked for under this company: the key is shared, so nothing may be written.
        new ReportRefreshService()->refresh(
            new LeadActivityDefinition(),
            $this->kanvasApp,
            $this->company,
            $theirActivityIds
        );

        $this->assertSame(
            0,
            $this->leadActivityTable($this->kanvasApp)->whereIn('activity_id', $theirActivityIds)->count()
        );

        $this->fillLeadActivity($this->kanvasApp, $other);

        $mineRows = $this->leadActivityRows($this->kanvasApp, $this->company);
        $theirRows = $this->leadActivityRows($this->kanvasApp, $other);
        $this->assertArrayHasKey(LeadActivityKindEnum::AI_MESSAGE->activityId($mySend->getId()), $mineRows);
        $this->assertSame([], array_intersect(array_keys($mineRows), $theirActivityIds));
        $this->assertEqualsCanonicalizing($theirActivityIds, array_keys($theirRows));
        $this->assertEquals($theirs->getId(), $theirRows[$theirActivityIds[0]]->lead_id);
    }

    private function otherCompany(): Companies
    {
        $other = Companies::factory()->create(['users_id' => $this->rep->getId()]);
        $other->associateApp($this->kanvasApp);

        return $other;
    }

    /**
     * @return array<int, int|null> recorded, delivered, opened, bounced, failed
     */
    private function outcome(object $row): array
    {
        return [$row->recorded, $row->delivered, $row->opened, $row->bounced, $row->failed];
    }
}
