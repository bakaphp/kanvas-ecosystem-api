<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Analytics\Actions\BuildAiOperationsConversationsAction;
use Kanvas\Analytics\Actions\BuildAiOperationsOverviewAction;
use Kanvas\Analytics\AiOperations\AiOperationsCohorts;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AiOperationsMetricEnum;
use Kanvas\Analytics\Enums\AiOperationsSegmentEnum;
use Kanvas\Analytics\Enums\AnalyticsBucketEnum;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Tests\Concerns\FillsLeadActivity;
use Tests\Concerns\SeedsLeadActivitySources;
use Tests\TestCase;

/**
 * The spec's §9 sample: leads A–F in one week of a New York dealer open 09:00–17:00 on weekdays.
 * A, B, D, F are new; C, E existed before. E's only send hard-bounced, so it is not worked.
 */
final class AiOperationsOverviewTest extends TestCase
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

    /** @var array<string, Lead> */
    private array $leads = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));

        $this->seedDealer();
        $this->seedSampleWeek();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearLeadActivity();

        parent::tearDown();
    }

    public function testTheSampleWeekGivesTheSpecsNumbers(): void
    {
        $overview = new BuildAiOperationsOverviewAction($this->cohorts())->execute();

        $this->assertSame(['total' => 4, 'new' => 3, 'existing' => 1], $overview['leads_worked']);

        $this->assertSame(6, $overview['messages_sent']['total']);
        $this->assertSame(4, $overview['messages_sent']['email']);
        $this->assertSame(2, $overview['messages_sent']['messaging']);
        $this->assertSame(1, $overview['messages_sent']['bounced']['value']);

        $this->assertSame(3, $overview['email_delivery']['delivered']['value']);
        $this->assertSame(2, $overview['email_delivery']['opened']['value']);
        $this->assertEqualsWithDelta(0.67, $overview['email_delivery']['open_rate']['value'], 0.01);

        $new = $overview['new_leads_engaged'];
        $this->assertSame([3, 2], [$new['worked'], $new['engaged']], 'B opted out, so only A and F count');
        $this->assertSame(1, $new['during_hours']['value'], 'A answered on a weekday morning');
        $this->assertSame(1, $new['after_hours']['value'], 'F answered on a Friday evening');

        $existing = $overview['existing_leads_engaged'];
        $this->assertSame([1, 1], [$existing['worked'], $existing['engaged']]);
        $this->assertSame(1, $existing['after_hours']['value']);

        $this->assertSame(2, $overview['handoffs']['total']);
        $this->assertNull($overview['handoffs']['worked']['value']);
        $this->assertSame(
            BuildAiOperationsOverviewAction::NOT_RECORDED_OUTCOME,
            $overview['handoffs']['worked']['reason']
        );

        $this->assertSame(1, $overview['ai_appointments']['total']['value']);
        $this->assertSame(1, $overview['assisted_sales']['count']);
        $this->assertNull($overview['assisted_sales']['gross']['value']);
        $this->assertSame(1, $overview['test_and_unassigned']['test_leads']);
    }

    public function testRepRowsAndSourcesFollowTheLeadsOwnerAndSource(): void
    {
        $overview = new BuildAiOperationsOverviewAction($this->cohorts())->execute();

        $row = collect($overview['reps'])->firstWhere('user.id', $this->rep->getId());
        $this->assertSame(4, $row['leads_worked']);
        $this->assertSame(2, $row['handoffs']);
        $this->assertSame(1, $row['ai_appointments']);
        $this->assertSame(
            [6, 0, 4],
            [$row['ai_sent'], $row['rep_sent'], $row['replies']],
            'the message columns follow the leaderboard: E\'s bounced send counts, the test lead\'s does not'
        );
        $this->assertNull($row['success_rate']['value']);

        $unassigned = collect($overview['by_source'])->firstWhere('name', 'Unassigned');
        $this->assertSame(4, $unassigned['incoming'], 'A, B, D and F were created this week');
        $this->assertSame(4, $unassigned['worked']);
    }

    public function testAnotherCompanysLeadsAndTestLeadsNeverCount(): void
    {
        $other = Companies::factory()->create(['users_id' => $this->rep->getId()]);
        $other->associateApp($this->kanvasApp);
        $theirs = $this->lead('2026-12-15 14:00:00', $other);
        $this->send($theirs, $this->sms, '2026-12-15 15:00:00', $other);
        $this->fillLeadActivity($this->kanvasApp, $other);

        $worked = $this->cohorts()->worked();

        $this->assertArrayNotHasKey($theirs->getId(), $worked);
        $this->assertArrayNotHasKey($this->leads['G']->getId(), $worked, 'G is a test lead');
        $this->assertCount(4, $worked);
    }

    public function testAnAppKeyNeverWidensTheLeadsToAnotherCompany(): void
    {
        $other = Companies::factory()->create(['users_id' => $this->rep->getId()]);
        $other->associateApp($this->kanvasApp);
        $theirs = $this->lead('2026-12-15 14:00:00', $other);
        $this->send($theirs, $this->sms, '2026-12-15 15:00:00', $other);
        $this->fillLeadActivity($this->kanvasApp, $other);

        app()->instance(AppKey::class, $this->kanvasApp->keys()->first());

        try {
            $worked = $this->cohorts()->worked();
            $tests = $this->cohorts()->testLeads();
        } finally {
            app()->forgetInstance(AppKey::class);
        }

        $this->assertArrayNotHasKey($theirs->getId(), $worked);
        $this->assertCount(4, $worked);
        $this->assertCount(1, $tests);
    }

    public function testADrillDownNeverListsOrPreviewsAnotherCompanysActivity(): void
    {
        $other = Companies::factory()->create(['users_id' => $this->rep->getId()]);
        $other->associateApp($this->kanvasApp);
        $theirs = $this->lead('2026-12-15 14:00:00', $other);
        $this->send($theirs, $this->sms, '2026-12-15 15:00:00', $other);
        // The newest message of all is on one of our leads' person, but in the other company.
        $foreign = $this->send($this->leads['F'], $this->sms, '2026-12-20 15:00:00', $other, linked: false);
        $this->fillLeadActivity($this->kanvasApp, $other);

        app()->instance(AppKey::class, $this->kanvasApp->keys()->first());

        try {
            $page = new BuildAiOperationsConversationsAction(
                cohorts: $this->cohorts(),
                metric: AiOperationsMetricEnum::LEADS_WORKED,
                perPage: 100,
            )->execute();
        } finally {
            app()->forgetInstance(AppKey::class);
        }

        $this->assertSame(4, $page['total']);
        $leadIds = array_map(fn (array $row) => $row['lead']->getId(), $page['data']);
        $previewIds = array_map(fn (array $row) => $row['last_message']['id'] ?? null, $page['data']);
        $this->assertNotContains($theirs->getId(), $leadIds);
        $this->assertNotContains($foreign->getId(), $previewIds);
    }

    public function testAnUnlinkedSendOnATestLeadIsNotHandedToThePersonsOlderLead(): void
    {
        $real = $this->lead('2026-11-20 14:00:00');
        $test = $this->lead('2026-12-15 14:00:00');
        Lead::query()->whereKey($test->getId())->update(['is_test' => true, 'people_id' => $real->people_id]);
        $test->refresh();

        $this->send($test, $this->sms, '2026-12-16 15:00:00', linked: false);

        $this->assertArrayNotHasKey($real->getId(), $this->cohorts()->worked());
    }

    public function testTheOwnerFilterNarrowsEveryNumber(): void
    {
        $somebodyElse = Users::factory()->create();

        $overview = new BuildAiOperationsOverviewAction($this->cohorts(ownerId: $somebodyElse->getId()))->execute();

        $this->assertSame(0, $overview['leads_worked']['total']);
        $this->assertSame(0, $overview['messages_sent']['total']);
        $this->assertSame(0, $overview['handoffs']['total']);
    }

    public function testAHandoffResentInTheWeekButFirstSentBeforeItDoesNotCount(): void
    {
        $this->handoff($this->leads['E'], '2026-12-01 12:00:00', sequence: 1);
        $this->handoff($this->leads['E'], '2026-12-16 12:00:00', sequence: 2);

        $this->assertArrayNotHasKey($this->leads['E']->getId(), $this->cohorts()->handoffs());
    }

    public function testADrillDownListsTheLeadsItsNumberCountedWithTheirLastMessage(): void
    {
        $page = new BuildAiOperationsConversationsAction(
            cohorts: $this->cohorts(),
            metric: AiOperationsMetricEnum::NEW_ENGAGED,
            segment: AiOperationsSegmentEnum::AFTER_HOURS,
        )->execute();

        $this->assertSame(1, $page['total']);
        $this->assertSame($this->leads['F']->getId(), $page['data'][0]['lead']->getId());
        $this->assertSame('contact', $page['data'][0]['last_message']['sender_type']);
        $this->assertSame('Friday works', $page['data'][0]['last_message']['text']);

        $worked = new BuildAiOperationsConversationsAction(
            cohorts: $this->cohorts(),
            metric: AiOperationsMetricEnum::LEADS_WORKED,
            perPage: 2,
            page: 2,
        )->execute();

        $this->assertSame(4, $worked['total']);
        $this->assertSame(2, $worked['last_page']);
        $this->assertCount(2, $worked['data']);
    }

    public function testASegmentThatDoesNotSplitTheMetricIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        new BuildAiOperationsConversationsAction(
            cohorts: $this->cohorts(),
            metric: AiOperationsMetricEnum::HANDOFFS,
            segment: AiOperationsSegmentEnum::EMAIL,
        )->execute();
    }

    /**
     * The cohorts read the lead activity table, so it is filled from what the test seeded first.
     */
    private function cohorts(?int $ownerId = null): AiOperationsCohorts
    {
        $this->fillLeadActivity($this->kanvasApp, $this->company);

        return new AiOperationsCohorts(
            app: $this->kanvasApp,
            company: $this->company,
            request: new AnalyticsRequest(
                from: Carbon::parse('2026-12-15', 'America/New_York')->startOfDay(),
                to: Carbon::parse('2026-12-21', 'America/New_York')->endOfDay(),
                bucket: AnalyticsBucketEnum::DAY,
                timezone: 'America/New_York',
            ),
            ownerId: $ownerId,
        );
    }

    /**
     * Times are UTC; New York is UTC-5 in December.
     */
    private function seedSampleWeek(): void
    {
        $sold = LeadStatus::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'name' => 'Sold',
            'is_default' => 0,
        ]);

        foreach (['A', 'B', 'D', 'F', 'G'] as $name) {
            $this->leads[$name] = $this->lead('2026-12-15 14:00:00');
        }
        $this->leads['C'] = $this->lead('2026-11-01 14:00:00');
        $this->leads['E'] = $this->lead('2026-11-01 14:00:00');
        Lead::query()->whereKey($this->leads['G']->getId())->update(['is_test' => true]);

        $this->delivered($this->send($this->leads['A'], $this->email, '2026-12-15 15:00:00'), opened: true);
        $this->send($this->leads['A'], $this->email, '2026-12-16 15:00:00', reply: 'Is it still available?');

        $this->send($this->leads['B'], $this->sms, '2026-12-15 15:00:00');
        $this->send($this->leads['B'], $this->sms, '2026-12-16 15:00:00', reply: 'STOP');
        $this->optOut($this->leads['B']);

        $this->delivered($this->send($this->leads['C'], $this->email, '2026-12-16 15:00:00'), opened: true);
        $this->send($this->leads['C'], $this->sms, '2026-12-17 03:00:00', reply: 'Call me tomorrow');

        $this->bounced($this->send($this->leads['E'], $this->email, '2026-12-16 15:00:00'));

        $this->send($this->leads['F'], $this->sms, '2026-12-16 15:00:00');
        $this->delivered($this->send($this->leads['F'], $this->email, '2026-12-17 15:00:00'), opened: false);
        $this->send($this->leads['F'], $this->sms, '2026-12-18 23:30:00', reply: 'Friday works');

        $this->send($this->leads['G'], $this->sms, '2026-12-16 15:00:00');

        $this->handoff($this->leads['C'], '2026-12-17 12:00:00');
        $this->handoff($this->leads['F'], '2026-12-18 12:00:00');
        $this->aiBooking($this->leads['F'], '2026-12-18 16:00:00');

        $this->leads['A']->leads_status_id = $sold->getId();
        $this->leads['A']->closed_at = Carbon::now();
        $this->leads['A']->saveOrFail();
    }
}
