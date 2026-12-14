<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Connectors\HubSpot\Actions\EnsureHubSpotEventsReceiverAction;
use Kanvas\Connectors\HubSpot\Actions\PushContactAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotContactAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotDealAction;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Jobs\SyncHubSpotObjectJob;
use Kanvas\Connectors\HubSpot\Mapping\ContactProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotEvents;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotSignature;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\HubSpot\Concerns\ConnectsHubSpot;
use Tests\TestCase;

#[Group('serial')]
final class HubSpotInboundTest extends TestCase
{
    use ConnectsHubSpot;
    use DatabaseTransactions;

    private const int HUB = 4242;

    private const string ENDPOINT = 'http://localhost/v1/receiver/hubspot';

    private const string SIGNED_ENDPOINT = 'https://localhost/v1/receiver/hubspot';

    private const int SIGNED_AT_MS = 1_765_000_000_000;

    protected $connectionsToTransact = [null, 'workflow', 'inventory', 'crm', 'social'];

    private IntegrationsCompany $row;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHubSpot();
        $this->row = $this->connectHubSpot(self::HUB);
    }

    protected function tearDown(): void
    {
        $this->tearDownHubSpot();
        parent::tearDown();
    }

    public function test_the_signature_is_checked_with_a_millisecond_timestamp_and_the_decoded_uri(): void
    {
        $signedAt = self::SIGNED_AT_MS;

        $this->assertTrue($this->signatureHolds('[]', (string) $signedAt, $signedAt + 1_000));
        $this->assertFalse($this->signatureHolds('[]', (string) intdiv($signedAt, 1000), $signedAt));
        $this->assertFalse($this->signatureHolds('[]', (string) $signedAt, $signedAt + 301_000));
        $this->assertFalse($this->signatureHolds('[{"x":1}]', (string) $signedAt, $signedAt));
    }

    /**
     * HubSpot signed an empty batch at SIGNED_AT_MS against the decoded URI; the request carries the
     * URI with its `:` still encoded.
     */
    private function signatureHolds(string $body, string $timestamp, int $nowMs): bool
    {
        $signed = 'POST' . 'https://api.example.test/v1/receiver/hubspot?x=a:b' . '[]' . self::SIGNED_AT_MS;

        return HubSpotSignature::isValid(
            method: 'POST',
            uri: 'https://api.example.test/v1/receiver/hubspot?x=a%3Ab',
            body: $body,
            timestamp: $timestamp,
            signature: base64_encode(hash_hmac('sha256', $signed, 'kanvas-secret', true)),
            secret: 'kanvas-secret',
            nowMs: $nowMs,
        );
    }

    public function test_a_signed_delivery_lands_on_the_company_receiver_and_queues_one_sync_per_object(): void
    {
        Queue::fake([SyncHubSpotObjectJob::class]);
        $events = [
            ['portalId' => self::HUB, 'subscriptionType' => 'deal.propertyChange', 'objectId' => 901, 'propertyName' => 'dealname'],
            ['portalId' => self::HUB, 'subscriptionType' => 'deal.propertyChange', 'objectId' => 901, 'propertyName' => 'amount'],
            ['portalId' => self::HUB, 'subscriptionType' => 'object.creation', 'objectTypeId' => '0-48', 'objectId' => 55],
            ['portalId' => 99999, 'subscriptionType' => 'deal.creation', 'objectId' => 1],
        ];

        $this->deliver($events)->assertOk();

        $receiver = new EnsureHubSpotEventsReceiverAction($this->row, $this->kanvasApp)->find();
        $call = ReceiverWebhookCall::query()->where('receiver_webhooks_id', $receiver->getId())->latest('id')->first();
        $this->assertCount(3, $call->payload['events']);
        Queue::assertPushed(SyncHubSpotObjectJob::class, 2);
        Queue::assertPushed(SyncHubSpotObjectJob::class, fn (SyncHubSpotObjectJob $job): bool => $job->objectTypeId === ObjectTypeEnum::DEAL->value && $job->objectId === '901' && $job->hubId === self::HUB);
        Queue::assertPushed(SyncHubSpotObjectJob::class, fn (SyncHubSpotObjectJob $job): bool => $job->objectTypeId === ObjectTypeEnum::CALL->value && $job->objectId === '55');
    }

    public function test_an_account_on_an_app_with_its_own_hubspot_app_only_takes_events_signed_by_it(): void
    {
        Queue::fake([SyncHubSpotObjectJob::class]);
        $this->kanvasApp->set(ConfigurationEnum::CLIENT_SECRET->value, 'own-secret');
        $events = [['portalId' => self::HUB, 'subscriptionType' => 'deal.propertyChange', 'objectId' => 901]];

        $this->deliver($events, 'kanvas-secret')->assertOk();
        Queue::assertNotPushed(SyncHubSpotObjectJob::class);

        $this->deliver($events, 'own-secret')->assertOk();
        Queue::assertPushed(SyncHubSpotObjectJob::class, 1);
    }

    public function test_an_unsigned_delivery_and_a_direct_post_to_the_company_receiver_are_refused(): void
    {
        $this->call('POST', self::ENDPOINT, [], [], [], ['CONTENT_TYPE' => 'application/json'], '[]')->assertStatus(401);

        $receiver = new EnsureHubSpotEventsReceiverAction($this->row, $this->kanvasApp)->find();
        $this->postJson('/v1/receiver/' . $receiver->uuid, [['portalId' => self::HUB]])->assertStatus(401);
    }

    public function test_our_own_writes_are_dropped_but_a_deletion_never_is(): void
    {
        $objects = HubSpotEvents::byObject([
            ['subscriptionType' => 'deal.propertyChange', 'objectId' => 1, 'changeSource' => 'INTEGRATION', 'sourceId' => '777'],
            ['subscriptionType' => 'deal.deletion', 'objectId' => 2, 'changeSource' => 'INTEGRATION', 'sourceId' => '777'],
            ['subscriptionType' => 'contact.propertyChange', 'objectId' => 3, 'changeSource' => 'CRM_UI', 'sourceId' => 'userId:12'],
        ], '777');

        $this->assertSame(['2', '3'], array_column($objects, 'id'));
    }

    public function test_a_merge_moves_the_merged_contacts_person_onto_an_unlinked_survivor(): void
    {
        $merged = $this->linkedPerson('3');
        $this->fakeContact(['email' => 'rosa-' . uniqid() . '@example.test']);

        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '8', [$this->contactMerge()])->execute();

        $this->assertSame($merged->getId(), $person->getId());
        $this->assertSame('8', $this->links()->objectId($merged->refresh(), CustomFieldEnum::CONTACT_ID));
    }

    public function test_a_merge_into_a_contact_already_linked_keeps_its_person_and_links_no_second_one(): void
    {
        $survivor = $this->linkedPerson('8');
        $merged = $this->linkedPerson('3');
        $this->fakeContact(['email' => 'rosa-' . uniqid() . '@example.test']);

        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '8', [$this->contactMerge()])->execute();

        $this->assertSame($survivor->getId(), $person->getId());
        $this->assertSame('3', $this->links()->objectId($merged->refresh(), CustomFieldEnum::CONTACT_ID));
    }

    public function test_an_association_change_syncs_the_record_the_association_starts_from(): void
    {
        $objects = HubSpotEvents::byObject([
            ['subscriptionType' => 'deal.associationChange', 'associationType' => 'DEAL_TO_CONTACT', 'fromObjectId' => 901, 'toObjectId' => 8],
            ['subscriptionType' => 'company.associationChange', 'associationType' => 'COMPANY_TO_CONTACT', 'fromObjectId' => 31, 'toObjectId' => 8],
            ['subscriptionType' => 'deal.associationChange', 'associationType' => 'CONTACT_TO_DEAL', 'fromObjectId' => 8, 'toObjectId' => 901],
        ], '777');

        $this->assertSame(
            [[ObjectTypeEnum::DEAL, '901'], [ObjectTypeEnum::COMPANY, '31']],
            array_map(fn (array $object): array => [$object['type'], $object['id']], $objects)
        );
    }

    public function test_a_deal_becomes_a_lead_whose_person_is_the_lowest_contact_and_the_rest_participants(): void
    {
        $this->fakeDeal(stage: 'closedwon', contacts: ['12', '7'], closeDate: '2026-11-30T10:00:00Z');

        $lead = new SyncHubSpotDealAction($this->hubSpotConnection(), '901')->execute();

        $this->assertSame('Fleet renewal', $lead->title);
        $this->assertSame('7', $this->links()->objectId(People::getById($lead->people_id), CustomFieldEnum::CONTACT_ID));
        $this->assertSame((int) $this->company->get(ConfigurationEnum::STATUS_MAP->value)['won'], (int) $lead->leads_status_id);
        $this->assertSame('2026-11-30', $lead->closed_at->format('Y-m-d'));
        $this->assertSame(1, LeadParticipant::query()->where('leads_id', $lead->getId())->count());
        $this->assertSame('901', $this->links()->objectId($lead, CustomFieldEnum::DEAL_ID));
    }

    public function test_a_deal_with_no_contact_waits(): void
    {
        $this->fakeDeal(stage: 'appointmentscheduled', contacts: []);

        $this->assertNull(new SyncHubSpotDealAction($this->hubSpotConnection(), '901')->execute());
        $this->assertNull($this->links()->find(Lead::class, CustomFieldEnum::DEAL_ID, '901'));
    }

    public function test_a_deal_deleted_in_hubspot_soft_deletes_its_lead_and_a_restore_brings_it_back(): void
    {
        $this->fakeDeal(stage: 'appointmentscheduled', contacts: ['7']);
        $lead = new SyncHubSpotDealAction($this->hubSpotConnection(), '901')->execute();

        $this->fakeHubSpot(['GET /crm/v3/objects/deals/901' => fn () => Http::response(['message' => 'Object not found'], 404)]);
        new SyncHubSpotDealAction($this->hubSpotConnection(), '901', [['subscriptionType' => 'deal.deletion']])->execute();
        $lead->refresh();

        $this->assertTrue((bool) $lead->is_deleted);
        $this->assertTrue(HubSpotLink::isDeleted($lead, CustomFieldEnum::DEAL_ID));

        $this->fakeDeal(stage: 'appointmentscheduled', contacts: ['7']);
        new SyncHubSpotDealAction($this->hubSpotConnection(), '901', [['subscriptionType' => 'deal.restore']])->execute();
        $lead->refresh();

        $this->assertFalse((bool) $lead->is_deleted);
        $this->assertFalse(HubSpotLink::isDeleted($lead, CustomFieldEnum::DEAL_ID));
    }

    public function test_a_lead_deleted_in_kanvas_is_not_brought_back_by_a_change_in_hubspot(): void
    {
        $this->fakeDeal(stage: 'appointmentscheduled', contacts: ['7']);
        $lead = new SyncHubSpotDealAction($this->hubSpotConnection(), '901')->execute();
        $lead->softDelete();

        $this->assertNull(new SyncHubSpotDealAction($this->hubSpotConnection(), '901')->execute());
        $this->assertTrue((bool) $lead->refresh()->is_deleted);
    }

    public function test_an_existing_contact_keeps_phone_and_mobile_types_when_the_number_is_shared(): void
    {
        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/7' => [
                'id' => '7',
                'properties' => ['firstname' => 'Maria', 'lastname' => 'Diaz', 'phone' => '+18095550123'],
            ],
        ]);
        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '7')->execute();

        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/7' => [
                'id' => '7',
                'properties' => [
                    'firstname' => 'Maria',
                    'lastname' => 'Diaz',
                    'phone' => '+18095550123',
                    'mobilephone' => '+18095550123',
                ],
            ],
        ]);
        new SyncHubSpotContactAction($this->hubSpotConnection(), '7')->execute();
        new SyncHubSpotContactAction($this->hubSpotConnection(), '7')->execute();

        $this->assertSame(['18095550123'], $person->getPhones()->pluck('value')->all());
        $this->assertSame(['18095550123'], $person->getCellPhones()->pluck('value')->all());
    }

    public function test_a_contact_matches_an_existing_person_by_email_and_a_gdpr_erase_opts_them_out(): void
    {
        $person = People::factory()->withAppId($this->kanvasApp->getId())->withCompanyId($this->company->getId())->create();
        $person->addEmail('work@example.test');
        $person->addEmail('maria@example.test');
        $person->addAddress(new Address(address: 'Old St 1', city: 'La Vega', is_default: true));
        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/7' => [
                'id' => '7',
                'properties' => [
                    'firstname' => 'Maria',
                    'lastname' => 'Diaz',
                    'email' => 'Maria@Example.test',
                    'address' => 'Calle 9',
                    'city' => 'Santiago',
                ],
            ],
        ]);

        $synced = new SyncHubSpotContactAction($this->hubSpotConnection(), '7')->execute();

        $this->assertSame($person->getId(), $synced->getId());
        $this->assertSame('Maria', $synced->firstname);
        $this->assertSame('maria@example.test', ContactProperties::slot($person, ContactTypeEnum::EMAIL)->value);
        $this->assertEqualsCanonicalizing(['maria@example.test', 'work@example.test'], $person->getEmails()->pluck('value')->all());
        $this->assertSame('Calle 9', $person->getDefaultAddress()->address);
        $this->assertEqualsCanonicalizing(['Calle 9', 'Old St 1'], $person->address()->pluck('address')->all());

        new SyncHubSpotContactAction($this->hubSpotConnection(), '7', [['subscriptionType' => 'contact.privacyDeletion']])->execute();
        $person->refresh();

        $this->assertSame('Erased', $person->firstname);
        $this->assertTrue((bool) $person->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertSame(0, $person->contacts()->count());
        $this->assertSame(0, $person->address()->count());
        $this->assertNull($this->links()->objectId($person, CustomFieldEnum::CONTACT_ID));

        $this->fakeHubSpot([]);
        $this->assertNull(new PushContactAction($person, $this->hubSpotConnection()->client)->execute());
        Http::assertNothingSent();
    }

    public function test_hubspot_edits_replace_the_synced_contact_details_and_clears_remove_them(): void
    {
        $this->fakeContact(['email' => 'rosa@example.test', 'phone' => '+1 809 555 0100']);
        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '8')->execute();
        $person->addEmail('rosa.personal@example.test');

        $this->fakeContact([
            'email' => 'rosa@newjob.test',
            'phone' => '',
            'address' => 'Calle 1',
            'city' => 'Santo Domingo',
        ]);
        new SyncHubSpotContactAction($this->hubSpotConnection(), '8')->execute();
        $person->refresh();

        $this->assertEqualsCanonicalizing(['rosa@newjob.test', 'rosa.personal@example.test'], $person->getEmails()->pluck('value')->all());
        $this->assertSame([], $person->getPhones()->pluck('value')->all());
        $this->assertSame('Santo Domingo', $person->getDefaultAddress()?->city);

        $outgoing = ContactProperties::fromPeople($person);
        $this->assertSame('rosa@newjob.test', $outgoing['email']);
        $this->assertSame('Calle 1', $outgoing['address']);

        $this->fakeHubSpot([]);
        $this->assertSame('8', new PushContactAction($person, $this->hubSpotConnection()->client)->execute());
        Http::assertNothingSent();
    }

    private function linkedPerson(string $contactId): People
    {
        $person = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $this->links()->set($person, CustomFieldEnum::CONTACT_ID, $contactId);

        return $person;
    }

    /**
     * @return array<string, mixed>
     */
    private function contactMerge(): array
    {
        return ['subscriptionType' => 'contact.merge', 'objectId' => 8, 'primaryObjectId' => 8, 'mergedObjectIds' => [3]];
    }

    /**
     * @param array<string, string> $properties
     */
    private function fakeContact(array $properties): void
    {
        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/8' => [
                'id' => '8',
                'properties' => ['firstname' => 'Rosa', 'lastname' => 'Mena', ...$properties],
            ],
        ]);
    }

    /**
     * @param list<string> $contacts
     */
    private function fakeDeal(string $stage, array $contacts, string $closeDate = ''): void
    {
        $routes = [
            'GET /crm/v3/objects/deals/901' => [
                'id' => '901',
                'properties' => [
                    'dealname' => 'Fleet renewal',
                    'description' => 'Ten vans',
                    'pipeline' => 'default',
                    'dealstage' => $stage,
                    'closedate' => $closeDate,
                ],
                'associations' => ['contacts' => ['results' => array_map(fn (string $id): array => ['id' => $id, 'type' => 'deal_to_contact'], $contacts)]],
            ],
        ];

        foreach ($contacts as $id) {
            $routes['GET /crm/v3/objects/contacts/' . $id] = [
                'id' => $id,
                'properties' => ['firstname' => 'Contact' . $id, 'lastname' => 'Test', 'email' => "contact{$id}." . self::HUB . '@example.test'],
            ];
        }

        $this->fakeHubSpot($routes);
    }

    public function test_a_delivery_the_load_balancer_forwards_as_http_on_443_is_checked_against_the_https_url(): void
    {
        Queue::fake([SyncHubSpotObjectJob::class]);
        $events = [['portalId' => self::HUB, 'subscriptionType' => 'contact.creation', 'objectId' => 77]];

        $this->deliver($events, headers: [
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'HTTP_X_FORWARDED_PORT' => '443',
        ])->assertOk();

        Queue::assertPushed(SyncHubSpotObjectJob::class, 1);
    }

    public function test_a_delivery_signed_over_http_is_refused(): void
    {
        $events = [['portalId' => self::HUB, 'subscriptionType' => 'contact.creation', 'objectId' => 77]];

        $this->deliver($events, signedUrl: self::ENDPOINT)->assertStatus(401);
    }

    /**
     * Sent over http, as the load balancer forwards it, and signed over the https URL HubSpot targets.
     *
     * @param list<array<string, mixed>> $events
     * @param array<string, string> $headers
     */
    private function deliver(
        array $events,
        string $secret = 'kanvas-secret',
        string $signedUrl = self::SIGNED_ENDPOINT,
        array $headers = []
    ) {
        $body = json_encode($events);
        $timestamp = (string) (int) floor(microtime(true) * 1000);
        $signature = base64_encode(hash_hmac('sha256', 'POST' . $signedUrl . $body . $timestamp, $secret, true));

        return $this->call('POST', self::ENDPOINT, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUBSPOT_SIGNATURE_V3' => $signature,
            'HTTP_X_HUBSPOT_REQUEST_TIMESTAMP' => $timestamp,
            ...$headers,
        ], $body);
    }
}
