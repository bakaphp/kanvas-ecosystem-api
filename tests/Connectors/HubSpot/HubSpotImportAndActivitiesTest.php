<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot;

use Baka\Enums\StateEnums;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Auth\Actions\RegisterUsersAppAction;
use Kanvas\Connectors\HubSpot\Actions\BackfillHubSpotNotesAction;
use Kanvas\Connectors\HubSpot\Actions\PushNoteAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotActivityAction;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Importers\HubSpotDealsImporter;
use Kanvas\Connectors\HubSpot\Importers\HubSpotUsersImporter;
use Kanvas\Connectors\HubSpot\Jobs\ReconcileHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\Jobs\SyncHubSpotObjectJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotOwners;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Connectors\HubSpot\Concerns\ConnectsHubSpot;
use Tests\TestCase;

#[Group('serial')]
final class HubSpotImportAndActivitiesTest extends TestCase
{
    use ConnectsHubSpot;
    use DatabaseTransactions;

    private const int HUB = 4242;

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

    public function test_an_imported_deal_adopts_its_persons_single_open_lead_instead_of_creating_one(): void
    {
        $person = $this->person('carla@example.test');
        $existing = $this->leadOf($person);
        $this->fakeDealWithContact('carla@example.test');

        $outcome = new HubSpotDealsImporter($this->row, auth()->user())->importOne('901', []);

        $this->assertSame(ImportOutcomeEnum::UPDATED, $outcome);
        $this->assertSame('901', $this->links()->objectId($existing->refresh(), CustomFieldEnum::DEAL_ID));
    }

    public function test_an_import_skips_ids_listed_from_an_account_the_company_no_longer_holds(): void
    {
        $this->fakeHubSpot(['GET /crm/v3/objects/deals' => ['results' => [['id' => '901']]]]);
        $importer = new HubSpotDealsImporter($this->row, auth()->user());

        $this->assertSame([self::HUB . ':901'], $importer->list([]));
        $this->assertSame('901', $importer->itemId(self::HUB . ':901'));
        $this->assertSame(ImportOutcomeEnum::SKIPPED, $importer->importOne('9999:901', []));
    }

    public function test_an_imported_deal_whose_person_has_two_open_leads_gets_its_own(): void
    {
        $person = $this->person('carla@example.test');
        $first = $this->leadOf($person);
        $second = $this->leadOf($person);
        $this->fakeDealWithContact('carla@example.test');

        $outcome = new HubSpotDealsImporter($this->row, auth()->user())->importOne('901', []);

        $this->assertSame(ImportOutcomeEnum::CREATED, $outcome);
        $this->assertNull($this->links()->objectId($first->refresh(), CustomFieldEnum::DEAL_ID));
        $this->assertNull($this->links()->objectId($second->refresh(), CustomFieldEnum::DEAL_ID));
    }

    public function test_a_lead_note_goes_to_hubspot_once_with_its_deal_and_contact(): void
    {
        $person = $this->person('carla@example.test');
        $this->links()->set($person, CustomFieldEnum::CONTACT_ID, '501');
        $lead = $this->leadOf($person);
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $note = new RecordLeadNoteAction($lead)->execute(
            body: 'Called, she wants the blue one',
            actingUser: auth()->user(),
            fromIa: false,
            isPublic: true,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
            runWorkflow: false,
        );
        $this->fakeHubSpot(['POST /crm/v3/objects/notes' => fn () => Http::response(['id' => '3001'])]);

        $this->assertSame('3001', new PushNoteAction($note, $lead, $this->row)->execute()['created']);
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/crm/v3/objects/notes')
            && $request['properties']['hs_note_body'] === 'Called, she wants the blue one'
            && array_column(array_column($request['associations'], 'types'), 0) === [
                ['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 214],
                ['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 202],
            ]);

        $this->fakeHubSpot([]);
        new PushNoteAction($note->refresh(), $lead, $this->row)->execute();
        Http::assertNothingSent();
    }

    public function test_the_signature_token_is_not_sent_to_hubspot_and_a_token_only_note_is_skipped(): void
    {
        $person = $this->person('carla@example.test');
        $this->links()->set($person, CustomFieldEnum::CONTACT_ID, '501');
        $lead = $this->leadOf($person);
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $note = new RecordLeadNoteAction($lead)->execute(
            body: "Called.\n\n[SIGNATURE]\n\nSee you soon.",
            actingUser: auth()->user(),
            fromIa: false,
            isPublic: true,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
            runWorkflow: false,
        );
        $this->fakeHubSpot(['POST /crm/v3/objects/notes' => fn () => Http::response(['id' => '3002'])]);

        $this->assertSame('3002', new PushNoteAction($note, $lead, $this->row)->execute()['created']);
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/crm/v3/objects/notes')
            && $request['properties']['hs_note_body'] === "Called.\n\nSee you soon.");

        $silent = new RecordLeadNoteAction($lead)->execute(
            body: '[SIGNATURE]',
            actingUser: auth()->user(),
            fromIa: false,
            isPublic: true,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
            runWorkflow: false,
        );
        $this->fakeHubSpot([]);

        $this->assertSame(['skipped' => 'Message has no text to note.'], new PushNoteAction($silent, $lead, $this->row)->execute());
        Http::assertNothingSent();
    }

    public function test_a_hubspot_call_becomes_a_note_on_its_lead_once_and_is_not_sent_back(): void
    {
        $lead = $this->leadOf($this->person('carla@example.test'));
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $this->fakeHubSpot([
            'GET /crm/v3/objects/calls/55' => [
                'id' => '55',
                'properties' => [
                    'hs_call_title' => 'Follow-up',
                    'hs_call_direction' => 'OUTBOUND',
                    'hs_call_duration' => '125000',
                    'hs_call_body' => '<p>Left a voicemail</p>',
                ],
                'associations' => ['deals' => ['results' => [['id' => '901']]]],
            ],
        ]);

        $note = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::CALL, '55')->execute();
        $again = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::CALL, '55')->execute();

        $this->assertSame($note->getId(), $again->getId());
        $this->assertSame($lead->getId(), $note->entity(Lead::class)?->getId());
        $this->assertSame("HubSpot call · Follow-up · OUTBOUND · 2:05\n\nLeft a voicemail", $note->contentText());
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'POST');
    }

    public function test_a_hubspot_activity_is_dated_when_it_happened_not_when_it_synced(): void
    {
        $lead = $this->leadOf($this->person('carla@example.test'));
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $this->fakeHubSpot([
            'GET /crm/v3/objects/emails/70' => [
                'id' => '70',
                'properties' => ['hs_timestamp' => '2026-12-11T16:08:00Z', 'hs_email_subject' => 'Demo'],
                'associations' => ['deals' => ['results' => [['id' => '901']]]],
            ],
            'GET /crm/v3/objects/emails/71' => [
                'id' => '71',
                'properties' => ['hs_timestamp' => '1797107400000', 'hs_email_subject' => 'Re: Demo'],
                'associations' => ['deals' => ['results' => [['id' => '901']]]],
            ],
        ]);

        $reply = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::EMAIL, '71')->execute();
        $sent = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::EMAIL, '70')->execute();

        $this->assertTrue($sent->refresh()->created_at->equalTo(Carbon::parse('2026-12-11T16:08:00Z')));
        $this->assertTrue($reply->refresh()->created_at->equalTo(Carbon::createFromTimestampMs(1_797_107_400_000)));
        $this->assertTrue($reply->created_at->greaterThan($sent->created_at));
    }

    public function test_a_hubspot_activity_is_written_by_its_owner_or_else_by_whoever_connected(): void
    {
        $beno = $this->teammate();
        $this->company->set(ConfigurationEnum::OWNERS->value, ['555' => $beno->getId()]);
        $lead = $this->leadOf($this->person('carla@example.test'));
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $this->fakeHubSpot([
            'GET /crm/v3/objects/emails/70' => $this->email('70', ['hubspot_owner_id' => '555']),
            'GET /crm/v3/objects/emails/71' => $this->email('71', ['hubspot_owner_id' => '999']),
        ]);

        $byBeno = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::EMAIL, '70')->execute();
        $byStranger = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::EMAIL, '71')->execute();

        $this->assertSame($beno->getId(), (int) $byBeno->refresh()->users_id);
        $this->assertSame($this->hubSpotConnection()->user->getId(), (int) $byStranger->refresh()->users_id);
    }

    public function test_the_users_import_matches_owners_reports_the_rest_and_credits_notes(): void
    {
        $beno = $this->teammate();
        $lead = $this->leadOf($this->person('carla@example.test'));
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $this->fakeHubSpot(['GET /crm/v3/objects/emails/70' => $this->email('70', ['hubspot_owner_id' => '555'])]);
        $note = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::EMAIL, '70')->execute();

        $pinned = $this->teammate();
        $pinned->set(HubSpotOwners::pinKey($this->company), '557');
        $this->fakeHubSpot([
            'GET /crm/v3/owners' => ['results' => [
                ['id' => '555', 'email' => $beno->email],
                ['id' => '556', 'email' => 'not-a-user@example.test'],
                ['id' => '557', 'email' => 'other-address@example.test'],
            ]],
            'POST /crm/v3/objects/emails/batch/read' => ['results' => [[
                'id' => '70',
                'properties' => ['hs_timestamp' => '2026-12-11T16:08:00Z', 'hubspot_owner_id' => '555'],
            ]]],
        ]);

        try {
            $summary = new HubSpotUsersImporter($this->row, auth()->user())->run([]);
        } finally {
            $pinned->del(HubSpotOwners::pinKey($this->company));
        }

        $this->assertSame(2, $summary['owners_matched']);
        $this->assertSame(['not-a-user@example.test'], $summary['owners_unmatched']);
        $this->assertSame(1, $summary['notes_checked']);
        $this->assertSame($beno->getId(), (int) $note->refresh()->users_id);
    }

    public function test_a_user_pinned_to_a_hubspot_owner_wins_over_the_email_match(): void
    {
        $byEmail = $this->teammate();
        $pinned = $this->teammate();
        $this->company->set(ConfigurationEnum::OWNERS->value, ['555' => $byEmail->getId()]);
        $pinned->set(HubSpotOwners::pinKey($this->company), '555');

        try {
            $this->assertSame($pinned->getId(), HubSpotOwners::userForOwner($this->company, '555'));
            $this->assertSame('555', HubSpotOwners::ownerForUser($this->company, $pinned->getId()));
        } finally {
            // user_config is outside the transactions this test rolls back.
            $pinned->del(HubSpotOwners::pinKey($this->company));
        }
    }

    public function test_notes_synced_before_are_redated_and_credited_from_hubspot(): void
    {
        $beno = $this->teammate();
        $this->company->set(ConfigurationEnum::OWNERS->value, ['555' => $beno->getId()]);
        $lead = $this->leadOf($this->person('carla@example.test'));
        $this->links()->set($lead, CustomFieldEnum::DEAL_ID, '901');
        $this->fakeHubSpot([
            'GET /crm/v3/objects/calls/55' => [
                'id' => '55',
                'properties' => ['hs_call_title' => 'Follow-up'],
                'associations' => ['deals' => ['results' => [['id' => '901']]]],
            ],
        ]);
        $note = new SyncHubSpotActivityAction($this->hubSpotConnection(), ObjectTypeEnum::CALL, '55')->execute();

        $this->fakeHubSpot([
            'POST /crm/v3/objects/calls/batch/read' => [
                'results' => [[
                    'id' => '55',
                    'properties' => ['hs_timestamp' => '2026-12-02T12:36:00Z', 'hubspot_owner_id' => '555'],
                ]],
            ],
        ]);
        $checked = new BackfillHubSpotNotesAction($this->hubSpotConnection())->execute();

        $note->refresh();
        $this->assertSame(1, $checked);
        $this->assertTrue($note->created_at->equalTo(Carbon::parse('2026-12-02T12:36:00Z')));
        $this->assertSame($beno->getId(), (int) $note->users_id);
    }

    public function test_the_reconciler_pulls_what_hubspot_changed_and_holds_the_watermark_while_hubspot_fails(): void
    {
        Queue::fake([SyncHubSpotObjectJob::class]);
        $watermark = $this->row->config[ConnectionConfigEnum::WATERMARK->value];

        $this->fakeHubSpot([
            'GET /crm/v3/owners' => ['results' => []],
            'GET /crm/v3/pipelines/deals' => ['results' => []],
            'POST /crm/v3/objects/*/search' => fn () => Http::response(['message' => 'unavailable'], 503),
        ]);
        new ReconcileHubSpotConnectionJob($this->row, $this->kanvasApp)->handle();
        $this->assertSame($watermark, $this->row->refresh()->config[ConnectionConfigEnum::WATERMARK->value]);

        $this->fakeHubSpot([
            'GET /crm/v3/owners' => ['results' => []],
            'GET /crm/v3/pipelines/deals' => ['results' => []],
            'POST /crm/v3/objects/deals/search' => ['results' => [['id' => '901', 'properties' => ['hs_lastmodifieddate' => now()->toIso8601String()]]]],
            'POST /crm/v3/objects/*/search' => ['results' => []],
        ]);
        new ReconcileHubSpotConnectionJob($this->row, $this->kanvasApp)->handle();

        Queue::assertPushed(SyncHubSpotObjectJob::class, fn (SyncHubSpotObjectJob $job): bool => $job->objectTypeId === ObjectTypeEnum::DEAL->value && $job->objectId === '901');
        $this->assertNotSame($watermark, $this->row->refresh()->config[ConnectionConfigEnum::WATERMARK->value]);
    }

    public function test_a_sync_out_of_tries_is_queued_again_by_the_next_catch_up_with_its_lifecycle_events(): void
    {
        Queue::fake([SyncHubSpotObjectJob::class]);
        $merge = ['subscriptionType' => 'contact.merge', 'objectId' => 7, 'mergedObjectIds' => [3]];
        new SyncHubSpotObjectJob(
            $this->row,
            $this->kanvasApp,
            self::HUB,
            ObjectTypeEnum::CONTACT->value,
            '7',
            [$merge, ['subscriptionType' => 'contact.propertyChange', 'objectId' => 7]]
        )->failed(new RuntimeException('HubSpot was down'));

        $this->fakeHubSpot([
            'GET /crm/v3/owners' => ['results' => []],
            'GET /crm/v3/pipelines/deals' => ['results' => []],
            'POST /crm/v3/objects/*/search' => ['results' => []],
        ]);
        new ReconcileHubSpotConnectionJob($this->row, $this->kanvasApp)->handle();

        Queue::assertPushed(SyncHubSpotObjectJob::class, fn (SyncHubSpotObjectJob $job): bool => $job->objectId === '7'
            && $job->objectTypeId === ObjectTypeEnum::CONTACT->value
            && $job->events === [$merge]);
        $this->assertSame([], $this->row->refresh()->config[ConnectionConfigEnum::RETRIES->value]);
    }

    private function teammate(): Users
    {
        $user = Users::factory()->create();
        new RegisterUsersAppAction($user, $this->kanvasApp)->execute((string) $user->password);
        $this->company->associateUser($user, StateEnums::YES->getValue(), $this->company->defaultBranch);
        $this->company->associateUserApp($user, $this->kanvasApp, StateEnums::YES->getValue());

        return $user;
    }

    /**
     * @param array<string, string> $properties
     * @return array<string, mixed>
     */
    private function email(string $id, array $properties): array
    {
        return [
            'id' => $id,
            'properties' => ['hs_timestamp' => '2026-12-11T16:08:00Z', 'hs_email_subject' => 'Demo', ...$properties],
            'associations' => ['deals' => ['results' => [['id' => '901']]]],
        ];
    }

    private function person(string $email): People
    {
        $person = People::factory()->withAppId($this->kanvasApp->getId())->withCompanyId($this->company->getId())->create([
            'firstname' => 'Carla',
            'lastname' => 'Ruiz',
        ]);
        $person->addEmail($email);

        return $person;
    }

    private function leadOf(People $person): Lead
    {
        $entryStage = HubSpotPipelines::entryStage($this->row, self::HUB);

        return Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withPeopleId($person->getId())
            ->create([
                'pipeline_id' => $entryStage->pipelines_id,
                'pipeline_stage_id' => $entryStage->getId(),
            ]);
    }

    private function fakeDealWithContact(string $email): void
    {
        $this->fakeHubSpot([
            'GET /crm/v3/objects/deals/901' => [
                'id' => '901',
                'properties' => ['dealname' => 'Carla SUV', 'pipeline' => 'default', 'dealstage' => 'appointmentscheduled'],
                'associations' => ['contacts' => ['results' => [['id' => '501']]]],
            ],
            'GET /crm/v3/objects/contacts/501' => [
                'id' => '501',
                'properties' => ['firstname' => 'Carla', 'lastname' => 'Ruiz', 'email' => $email],
            ],
        ]);
    }
}
