<?php

declare(strict_types=1);

namespace Tests\GraphQL\Analytics;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityProvider;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\FillsLeadActivity;
use Tests\TestCase;

/**
 * The dashboard's GraphQL surface: every field of the contract resolves, and nothing of another
 * company comes back. The numbers themselves are tested in Tests\Guild\Leads\AiOperationsOverviewTest.
 *
 * Serial: the dashboard is behind an app setting, which lives in Redis shared by every worker.
 */
#[Group('serial')]
final class AiOperationsQueryTest extends TestCase
{
    use DatabaseTransactions;
    use FillsLeadActivity;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social'];

    private const string RANGE = '$from: Date!, $to: Date!';

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $app->set(LeadActivityProvider::APP_SETTING, 1);
        $this->fillLeadActivitySince($app, auth()->user()->getCurrentCompany(), Carbon::now()->subHour());
    }

    protected function tearDown(): void
    {
        app(Apps::class)->del(LeadActivityProvider::APP_SETTING);
        $this->clearLeadActivity();

        parent::tearDown();
    }

    public function testTheDashboardIsRefusedForAnAppThatHasNotTurnedItOn(): void
    {
        app(Apps::class)->del(LeadActivityProvider::APP_SETTING);

        $this->graphQL('
            query(' . self::RANGE . ') {
                aiOperationsOverview(from: $from, to: $to) { as_of }
            }', $this->range())
            ->assertGraphQLErrorMessage('The Sales AI Performance dashboard is not turned on for this app.');
    }

    public function testTheOverviewResolvesEveryField(): void
    {
        $this->resolved('
            query(' . self::RANGE . ') {
                aiOperationsOverview(from: $from, to: $to) {
                    from to timezone as_of
                    leads_worked { total new existing }
                    messages_sent { total email messaging bounced { value reason } }
                    email_delivery {
                        sent
                        delivered { value reason } opened { value reason } bounced { value reason }
                        delivery_rate { value reason } open_rate { value reason }
                    }
                    new_leads_engaged {
                        worked engaged rate email messaging
                        during_hours { value reason } after_hours { value reason }
                    }
                    existing_leads_engaged { worked engaged }
                    ai_appointments { total { value reason } during_hours { value } after_hours { value } }
                    handoffs {
                        total by_type { name key count }
                        phone_call_requests { value reason } acquired_phone_numbers { value reason }
                        awaiting_sales_response { value reason } worked { value reason }
                    }
                    assisted_sales { count gross { value reason } note }
                    reps {
                        user { id } name leads_worked ai_sent rep_sent replies median_response_seconds
                        handoffs handoffs_worked { value reason } handoffs_awaiting { value }
                        success_rate { value reason } ai_appointments
                    }
                    by_source { source { id } name incoming worked engaged handoffs ai_appointments }
                    test_and_unassigned { test_leads unassigned_owner unassigned_source }
                    caveats
                }
            }', 'aiOperationsOverview')
            ->assertJsonPath('data.aiOperationsOverview.handoffs.worked.value', null)
            ->assertJsonPath('data.aiOperationsOverview.assisted_sales.gross.value', null);
    }

    public function testTheOtherQueriesResolve(): void
    {
        $this->resolved('
            query(' . self::RANGE . ') {
                assistedSalesAttribution(from: $from, to: $to, population: ALL, first: 5) {
                    population leads sold unassisted assisted_by_either assisted_by_both total_rows note
                    assisted_by_ai { count share }
                    assisted_by_action { count share shared_action submitted_action }
                    by_type { type leads }
                    outcomes { assisted_by_ai { leads sold sold_rate } }
                    lead_rows { lead { id } sold assisted_by_ai created_at }
                }
                engagementLeaderboard(from: $from, to: $to, channel: SMS) {
                    rows { user { id } name total_sent ai_sent rep_sent replies reply_rate median_response_seconds appointments }
                    team { total_sent ai_share reps }
                }
                aiOperationsConversations(from: $from, to: $to, metric: LEADS_WORKED, segment: NEW, search: "a") {
                    total current_page per_page last_page
                    data {
                        lead { id } owner { id } source { id } activity_at
                        last_message { id text channel sender_type created_at }
                    }
                }
            }', 'assistedSalesAttribution')
            ->assertJsonPath('data.assistedSalesAttribution.population', 'ALL');
    }

    public function testHandoffsListOnlyTheCallersCompany(): void
    {
        $app = app(Apps::class);
        $mine = $this->leadIn(auth()->user()->getCurrentCompany());
        $other = Companies::factory()->create(['users_id' => auth()->user()->getId()]);
        $other->associateApp($app);
        $theirs = $this->leadIn($other);

        foreach ([$mine, $theirs] as $lead) {
            LeadHandOffNotification::query()->insert([
                'apps_id' => $app->getId(),
                'companies_id' => $lead->companies_id,
                'leads_id' => $lead->getId(),
                'sequence' => 1,
                'handoff_type' => 'service',
                'reason' => 'price_disclosure',
                'assigned_users_id' => auth()->user()->getId(),
                'created_at' => Carbon::now(),
            ]);
        }

        $this->fillLeadActivitySince($app, $mine->company, Carbon::now()->subHour());
        $this->fillLeadActivitySince($app, $other, Carbon::now()->subHour());

        $rows = $this->resolved('
            query(' . self::RANGE . ') {
                leadHandoffs(from: $from, to: $to, handoff_type: "service", first: 100) {
                    total
                    by_type { key count }
                    rows { lead { id } handoff_type handed_off_at notifications_sent reason summary assigned_to { id } }
                }
            }', 'leadHandoffs')->json('data.leadHandoffs.rows');

        $ids = array_column(array_column($rows, 'lead'), 'id');
        $this->assertContains((string) $mine->getId(), $ids);
        $this->assertNotContains((string) $theirs->getId(), $ids);
    }

    public function testAnUnknownSegmentForTheMetricIsAnError(): void
    {
        $this->graphQL('
            query(' . self::RANGE . ') {
                aiOperationsConversations(from: $from, to: $to, metric: HANDOFFS, segment: EMAIL) { total }
            }', $this->range())
            ->assertGraphQLErrorMessage('Segment EMAIL does not apply to HANDOFFS.');
    }

    private function resolved(string $query, string $field): TestResponse
    {
        $response = $this->graphQL($query, $this->range());

        if ($response->json('errors')) {
            $this->fail('GraphQL errors: ' . json_encode($response->json('errors')));
        }

        return $response->assertJsonStructure(['data' => [$field]]);
    }

    /**
     * @return array{from: string, to: string}
     */
    private function range(): array
    {
        return [
            'from' => Carbon::now()->subDays(7)->toDateString(),
            'to' => Carbon::now()->addDay()->toDateString(),
        ];
    }

    private function leadIn(Companies $company): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $company->getId())
            ->create();
    }
}
