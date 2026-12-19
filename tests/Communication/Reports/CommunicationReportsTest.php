<?php

declare(strict_types=1);

namespace Tests\Communication\Reports;

use App\GraphQL\Communication\Queries\CommunicationReportQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Actions\RecordDeliveryEventAction;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\DataTransferObject\Tracking;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadFilterEnum;
use Kanvas\Guild\Organizations\Models\Organization;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

/**
 * Sends are dated in 2031 so a company-wide report sees only this test's rows on a shared database.
 */
final class CommunicationReportsTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'ecosystem'];

    private const string STATS = '
        query ($from: Date, $to: Date, $people: ID, $organization: ID) {
            communicationStats(from: $from, to: $to, people_id: $people, organization_id: $organization) {
                total sent delivered opened clicked bounced failed skipped
                delivery_rate open_rate click_rate bounce_rate
                by_channel { channel total sent failed }
                previous { sent delivered }
                periods { period sent delivered }
            }
        }';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useFakeProvider();
        $this->defaultSmsConnection();
    }

    public function testASendRecordsItsLeadCampaignAndThePersonsOrganizations(): void
    {
        $person = $this->personWithCellphone('+18095550601');
        $organization = $this->organizationWith($person);
        $lead = $this->leadOf($person);
        $recipient = $this->campaignRecipient($person);

        $delivery = $this->send(
            $person,
            new Tracking(leadId: $lead->getId(), campaignRecipientId: $recipient->getId())
        );
        $request = $delivery->request;

        $this->assertSame($lead->getId(), (int) $request->leads_id);
        $this->assertSame($recipient->lead_campaigns_id, (int) $request->lead_campaigns_id);
        $this->assertSame($recipient->getId(), (int) $request->campaign_recipient_id);
        $this->assertSame(
            [$organization->getId()],
            DB::connection('workflow')
                ->table('communication_request_organizations')
                ->where('request_id', $request->getId())
                ->pluck('organizations_id')
                ->map(fn ($id): int => (int) $id)
                ->all()
        );
    }

    public function testAnOrganizationOfAnotherCompanyIsNotRecordedOnTheSend(): void
    {
        $person = $this->personWithCellphone('+18095550610');
        $this->organizationWith($person, $this->otherCompany());

        $request = $this->send($person)->request;

        $this->assertFalse(
            DB::connection('workflow')
                ->table('communication_request_organizations')
                ->where('request_id', $request->getId())
                ->exists()
        );
    }

    public function testStatsCountEachOutcomeWithRatesAndThePeriodBefore(): void
    {
        $person = $this->personWithCellphone('+18095550602');

        $opened = $this->sendOn($person, '2031-03-10 12:00:00');
        $this->report($opened, DeliveryStatusEnum::DELIVERED, 'delivered');
        $this->report($opened, DeliveryStatusEnum::READ, 'read');

        $clicked = $this->sendOn($person, '2031-03-11 12:00:00');
        $this->report($clicked, DeliveryStatusEnum::READ, 'clicked');

        $bounced = $this->sendOn($person, '2031-03-12 12:00:00');
        $this->report($bounced, DeliveryStatusEnum::FAILED, 'failed');

        $this->sendOn($person, '2031-03-13 12:00:00');

        $neverLeft = $this->sendOn($person, '2031-03-14 12:00:00');
        $neverLeft->forceFill(['accepted_at' => null])->saveOrFail();
        $neverLeft->finishWithoutSending(DeliveryStatusEnum::FAILED, 'no_connection');

        $earlier = $this->sendOn($person, '2031-02-20 12:00:00');
        $this->report($earlier, DeliveryStatusEnum::DELIVERED, 'delivered');

        $stats = $this->graphQL(self::STATS, ['from' => '2031-03-01', 'to' => '2031-03-31'])
            ->assertSuccessful()
            ->json('data.communicationStats');

        $this->assertSame(5, $stats['total']);
        $this->assertSame(4, $stats['sent']);
        $this->assertSame(2, $stats['delivered']);
        $this->assertSame(2, $stats['opened']);
        $this->assertSame(1, $stats['clicked']);
        $this->assertSame(1, $stats['bounced']);
        $this->assertSame(1, $stats['failed'], 'the bounce is not also a failure');
        $this->assertEquals(50.0, $stats['delivery_rate']);
        $this->assertEquals(100.0, $stats['open_rate']);
        $this->assertEquals(50.0, $stats['click_rate']);
        $this->assertEquals(25.0, $stats['bounce_rate']);
        $this->assertSame([['channel' => 'sms', 'total' => 5, 'sent' => 4, 'failed' => 1]], $stats['by_channel']);
        $this->assertSame(['sent' => 1, 'delivered' => 1], $stats['previous']);
        $this->assertCount(5, $stats['periods']);

        $range = ['from' => '2031-03-01', 'to' => '2031-03-31'];
        $live = $this->graphQL(self::STATS, [...$range, 'people' => $person->getId()])
            ->assertSuccessful()
            ->json('data.communicationStats');

        $this->assertSame($stats, $live, 'the daily totals and a count of the deliveries agree');
    }

    public function testAnOrganizationsStatsCountOnlyTheSendsToItsMembers(): void
    {
        $member = $this->personWithCellphone('+18095550603');
        $organization = $this->organizationWith($member);
        $this->sendOn($member, '2031-03-10 12:00:00');
        $this->sendOn($this->personWithCellphone('+18095550604'), '2031-03-10 12:00:00');

        $stats = $this->graphQL(self::STATS, [
            'from' => '2031-03-01',
            'to' => '2031-03-31',
            'organization' => $organization->getId(),
        ])->assertSuccessful()->json('data.communicationStats');

        $this->assertSame(1, $stats['total']);
    }

    public function testAnotherCompanysSendsAreNeverCounted(): void
    {
        $person = $this->personWithCellphone('+18095550605');
        $theirs = $this->sendOn($person, '2031-03-10 12:00:00');
        $theirs->forceFill(['companies_id' => $this->otherCompany()->getId()])->saveOrFail();

        foreach ([[], ['people' => $person->getId()]] as $filter) {
            $stats = $this->graphQL(self::STATS, ['from' => '2031-03-01', 'to' => '2031-03-31', ...$filter])
                ->assertSuccessful()
                ->json('data.communicationStats');

            $this->assertSame(0, $stats['total']);
        }
    }

    public function testAnAppKeyNeverWidensTheHistoryToAnotherCompany(): void
    {
        $person = $this->personWithCellphone('+18095550611');
        $ours = $this->sendOn($person, '2031-04-10 12:00:00');
        $theirs = $this->sendOn($person, '2031-04-11 12:00:00');
        $theirs->forceFill(['companies_id' => $this->otherCompany()->getId()])->saveOrFail();

        app()->instance(AppKey::class, app(Apps::class)->keys()->first());

        try {
            $history = $this->graphQL('
                query { communicationDeliveries(from: "2031-04-01", to: "2031-04-30") { data { id } } }
            ')->assertSuccessful()->json('data.communicationDeliveries.data');
        } finally {
            app()->forgetInstance(AppKey::class);
        }

        $this->assertSame([(string) $ours->getId()], array_column($history, 'id'));
    }

    public function testAPersonsHistoryListsEachSendWithItsEvents(): void
    {
        $person = $this->personWithCellphone('+18095550606');
        $lead = $this->leadOf($person);
        $delivered = $this->send($person, new Tracking(leadId: $lead->getId()));
        $this->report($delivered, DeliveryStatusEnum::DELIVERED, 'delivered');
        $bounced = $this->send($person);
        $this->report($bounced, DeliveryStatusEnum::FAILED, 'failed');
        $this->send($this->personWithCellphone('+18095550607'));

        $history = $this->graphQL('
            query ($people: ID) {
                communicationDeliveries(people_id: $people) {
                    data {
                        id status delivered_at bounced_at
                        events { provider_status }
                        request { person { id } lead { id } }
                    }
                    paginatorInfo { total }
                }
            }', ['people' => $person->getId()])->assertSuccessful()->json('data.communicationDeliveries');

        $this->assertSame(2, $history['paginatorInfo']['total']);
        $this->assertSame((string) $bounced->getId(), (string) $history['data'][0]['id']);
        $this->assertNotNull($history['data'][0]['bounced_at']);
        $this->assertSame('delivered', $history['data'][1]['events'][0]['provider_status']);
        $this->assertSame((string) $person->getId(), (string) $history['data'][1]['request']['person']['id']);
        $this->assertSame((string) $lead->getId(), (string) $history['data'][1]['request']['lead']['id']);

        $onlyBounced = $this->graphQL('
            query ($people: ID) { communicationDeliveries(people_id: $people, outcome: "bounced") { data { id } } }
        ', ['people' => $person->getId()])->assertSuccessful()->json('data.communicationDeliveries.data');

        $this->assertSame([(string) $bounced->getId()], array_column($onlyBounced, 'id'));
    }

    public function testTheHistoryReadsADayOnTheCompanysClockAsTheStatsDo(): void
    {
        $this->companyOnClock('America/Santo_Domingo');
        $person = $this->personWithCellphone('+18095550611');
        $lateEvening = $this->sendOn($person, '2031-03-11 02:00:00');
        $range = ['from' => '2031-03-10', 'to' => '2031-03-10', 'people' => $person->getId()];

        $history = $this->graphQL('
            query ($from: Date, $to: Date, $people: ID) {
                communicationDeliveries(from: $from, to: $to, people_id: $people) { data { id } }
            }', $range)->assertSuccessful()->json('data.communicationDeliveries.data');
        $stats = $this->graphQL(self::STATS, $range)
            ->assertSuccessful()
            ->json('data.communicationStats');

        $this->assertSame([(string) $lateEvening->getId()], array_column($history, 'id'));
        $this->assertSame(1, $stats['total']);
    }

    public function testThePeriodBeforeADayWithAClockChangeIsTheDayBefore(): void
    {
        $this->companyOnClock('America/New_York');
        $person = $this->personWithCellphone('+18095550617');
        $this->sendOn($person, '2026-10-30 16:00:00');
        $this->sendOn($person, '2026-10-31 16:00:00');

        // 1 November 2026 is 25 hours long in New York.
        $stats = $this->graphQL(self::STATS, ['from' => '2026-11-01', 'to' => '2026-11-01'])
            ->assertSuccessful()
            ->json('data.communicationStats');

        $this->assertSame(1, $stats['previous']['sent'], 'only 31 October');
    }

    public function testACampaignMadeLateInTheCompanysDayCountsItsFirstSends(): void
    {
        $this->companyOnClock('America/Santo_Domingo');
        $person = $this->personWithCellphone('+18095550612');
        $recipient = $this->campaignRecipient($person);
        $delivery = $this->send($person, new Tracking(campaignRecipientId: $recipient->getId()));
        $recipient->campaign->forceFill(['created_at' => Carbon::parse('2031-03-10 02:00:00')])->saveOrFail();
        $delivery->forceFill(['created_at' => Carbon::parse('2031-03-10 02:05:00')])->saveOrFail();

        Carbon::setTestNow('2031-03-10 02:10:00');

        try {
            $stats = new CommunicationReportQuery()->campaign($recipient->campaign->refresh());
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(1, $stats['sent']);
    }

    public function testACampaignShowsHowItsSendsWentAndEachRecipientsDelivery(): void
    {
        $person = $this->personWithCellphone('+18095550608');
        $recipient = $this->campaignRecipient($person);
        $delivery = $this->send($person, new Tracking(campaignRecipientId: $recipient->getId()));
        $this->report($delivery, DeliveryStatusEnum::DELIVERED, 'delivered');
        $notSentYet = CampaignRecipient::pending(
            $recipient->campaign,
            leadId: null,
            peopleId: $this->personWithCellphone('+18095550616')->getId()
        );
        $notSentYet->saveOrFail();

        $campaign = $this->graphQL('
            query ($id: Mixed) {
                leadCampaigns(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        delivery_stats { sent delivered bounced }
                        recipients { data { id delivery { status delivered_at } } }
                    }
                }
            }', ['id' => $recipient->lead_campaigns_id])
            ->assertSuccessful()
            ->json('data.leadCampaigns.data.0');

        $this->assertSame(['sent' => 1, 'delivered' => 1, 'bounced' => 0], $campaign['delivery_stats']);
        $byRecipient = array_combine(
            array_column($campaign['recipients']['data'], 'id'),
            array_column($campaign['recipients']['data'], 'delivery')
        );
        $this->assertSame('delivered', $byRecipient[(string) $recipient->getId()]['status']);
        $this->assertNull($byRecipient[(string) $notSentYet->getId()], 'one query for the page, each its own');
    }

    public function testASendWhoseSnapshotWasEmptyKeepsItWhenThePersonJoinsLater(): void
    {
        $person = $this->personWithCellphone('+18095550613');
        $snapshotted = $this->send($person)->request;
        $old = $this->send($person)->request;
        $old->forceFill(['organizations_recorded_at' => null])->saveOrFail();
        $organization = $this->organizationWith($person);

        $this->artisan('communication:backfill-reports')->assertSuccessful();

        $organizations = fn (int $requestId): array => DB::connection('workflow')
            ->table('communication_request_organizations')
            ->where('request_id', $requestId)
            ->pluck('organizations_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertSame([], $organizations($snapshotted->getId()), 'it was in none when it was sent');
        $this->assertSame([$organization->getId()], $organizations($old->getId()), 'never snapshotted');
        $this->assertNotNull($old->refresh()->organizations_recorded_at);
    }

    public function testSendsAboutARecordAreFoundByIt(): void
    {
        config(['communication.report_entities.person' => People::class]);
        $person = $this->personWithCellphone('+18095550614');
        $about = $this->send($person, new Tracking(entity: $person));
        $this->send($person);

        $this->assertTrue($about->request->entity->is($person));

        $found = $this->graphQL('
            query ($id: ID) {
                communicationDeliveries(entity_type: "person", entity_id: $id) {
                    data { id request { entity_type entity_id } }
                }
            }', ['id' => $person->getId()])->assertSuccessful()->json('data.communicationDeliveries.data');

        $this->assertSame([(string) $about->getId()], array_column($found, 'id'));
        $this->assertSame('person', $found[0]['request']['entity_type']);

        $this->graphQL('query { communicationDeliveries(entity_type: "users", entity_id: 1) { data { id } } }')
            ->assertGraphQLErrorMessage('Unknown entity_type users.');
    }

    /**
     * Serial: the app setting is shared by every test process.
     */
    #[Group('serial')]
    public function testATeammateWhoSeesOnlyTheirLeadsSeesOnlyWhatTheySent(): void
    {
        $app = $this->currentApp();
        $person = $this->personWithCellphone('+18095550615');
        $mine = $this->communication()
            ->send($person, 'Mine', channels: ['sms'], from: Sender::user(auth()->user()))
            ->delivery(ChannelTypeEnum::SMS);
        $this->send($person);

        $recipient = $this->campaignRecipient($person);
        $this->send($person, new Tracking(campaignRecipientId: $recipient->getId()));

        $rep = Mockery::mock(auth()->user())->makePartial();
        $rep->shouldReceive('isAdmin')->andReturn(false);
        $this->actingAs($rep, 'api');
        $app->set(LeadFilterEnum::FITTER_BY_USER->value, 1);

        try {
            $seen = $this->graphQL('
                query ($people: ID) { communicationDeliveries(people_id: $people) { data { id } } }
            ', ['people' => $person->getId()])->assertSuccessful()->json('data.communicationDeliveries.data');
            $campaign = $this->graphQL('
                query ($id: Mixed) {
                    leadCampaigns(where: { column: ID, operator: EQ, value: $id }) {
                        data { delivery_stats { total } recipients { data { delivery { status } } } }
                    }
                }', ['id' => $recipient->lead_campaigns_id])->assertSuccessful()->json('data.leadCampaigns.data.0');
        } finally {
            $app->del(LeadFilterEnum::FITTER_BY_USER->value);
        }

        $this->assertSame([(string) $mine->getId()], array_column($seen, 'id'));
        $this->assertSame(0, $campaign['delivery_stats']['total'], 'the campaign was sent by someone else');
        $this->assertNull($campaign['recipients']['data'][0]['delivery']);
    }

    public function testSendsAreNarrowedToWhoTheyWereRecordedAsComingFrom(): void
    {
        $person = $this->personWithCellphone('+18095550616');
        $byRep = $this->communication()
            ->send($person, 'From the rep', channels: ['sms'], from: Sender::user(auth()->user()))
            ->delivery(ChannelTypeEnum::SMS);
        $byRep->forceFill(['created_at' => Carbon::parse('2031-03-10 12:00:00')])->saveOrFail();
        $this->sendOn($person, '2031-03-10 12:00:00');

        $query = '
            query ($people: ID, $sender: String) {
                communicationDeliveries(people_id: $people, sender_type: $sender) { data { id } }
                communicationStats(people_id: $people, sender_type: $sender, from: "2031-03-01", to: "2031-03-31") { total }
            }';

        $rep = $this->graphQL($query, ['people' => $person->getId(), 'sender' => 'user'])->assertSuccessful();
        $this->assertSame(
            [(string) $byRep->getId()],
            array_column($rep->json('data.communicationDeliveries.data'), 'id')
        );
        $this->assertSame(1, $rep->json('data.communicationStats.total'));

        $ai = $this->graphQL($query, ['people' => $person->getId(), 'sender' => 'agent'])->assertSuccessful();
        $this->assertSame([], $ai->json('data.communicationDeliveries.data'));
        $this->assertSame(0, $ai->json('data.communicationStats.total'));

        $this->graphQL($query, ['people' => $person->getId(), 'sender' => 'robot'])
            ->assertGraphQLErrorMessage('Unknown sender_type robot. Use agent or user.');
    }

    public function testTheBackfillRebuildsOutcomesAndCampaignsFromWhatIsStored(): void
    {
        $person = $this->personWithCellphone('+18095550609');
        $recipient = $this->campaignRecipient($person);
        $delivery = $this->send($person, new Tracking(campaignRecipientId: $recipient->getId()));
        $this->report($delivery, DeliveryStatusEnum::DELIVERED, 'delivered');
        $this->report($delivery, DeliveryStatusEnum::READ, 'read');
        $this->report($delivery, DeliveryStatusEnum::READ, 'read', Carbon::parse('2031-03-10 13:00:00'));

        $delivery->forceFill(['delivered_at' => null, 'opened_at' => null, 'open_count' => 0])->saveOrFail();
        $delivery->request->forceFill(['lead_campaigns_id' => null])->saveOrFail();

        $this->artisan('communication:backfill-reports')->assertSuccessful();
        $this->artisan('communication:backfill-reports')->assertSuccessful();

        $delivery->refresh();
        $this->assertNotNull($delivery->delivered_at);
        $this->assertNotNull($delivery->opened_at);
        $this->assertSame(2, $delivery->open_count, 'a second run counts the same opens');
        $this->assertSame(
            $recipient->lead_campaigns_id,
            (int) $delivery->request->refresh()->lead_campaigns_id
        );
    }

    private function send(People $person, ?Tracking $tracking = null): Delivery
    {
        return $this->communication()
            ->send($person, 'Hello', channels: ['sms'], tracking: $tracking)
            ->delivery(ChannelTypeEnum::SMS);
    }

    private function sendOn(People $person, string $at): Delivery
    {
        $delivery = $this->send($person);
        $delivery->forceFill(['created_at' => Carbon::parse($at)])->saveOrFail();

        return $delivery;
    }

    private function report(
        Delivery $delivery,
        DeliveryStatusEnum $status,
        string $providerStatus,
        ?Carbon $at = null
    ): void {
        new RecordDeliveryEventAction(
            delivery: $delivery,
            status: $status,
            providerStatus: $providerStatus,
            occurredAt: $at ?? Carbon::parse('2031-03-10 12:30:00')
        )->execute();
    }

    private function companyOnClock(string $timezone): void
    {
        $company = $this->currentCompany();
        $company->timezone = $timezone;
        $company->saveOrFail();
    }

    private function organizationWith(People $person, ?Companies $company = null): Organization
    {
        $organization = Organization::create([
            'apps_id' => $this->currentApp()->getId(),
            'companies_id' => ($company ?? $this->currentCompany())->getId(),
            'users_id' => auth()->user()->getId(),
            'name' => 'Report org ' . uniqid(),
        ]);
        $organization->addPeople($person);

        return $organization;
    }

    private function campaignRecipient(People $person): CampaignRecipient
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->currentApp()->getId();
        $campaign->companies_id = $this->currentCompany()->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'sms';
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::SENT->value;
        $campaign->total_recipients = 1;
        $campaign->sent_count = 1;
        $campaign->saveOrFail();

        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: $person->getId());
        $recipient->status = CampaignRecipientStatusEnum::SENT->value;
        $recipient->saveOrFail();

        return $recipient;
    }
}
