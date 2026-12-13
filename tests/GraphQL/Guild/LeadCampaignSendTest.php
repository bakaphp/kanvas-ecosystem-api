<?php

declare(strict_types=1);

namespace Tests\GraphQL\Guild;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessLeadCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Templates\Blank;
use Tests\TestCase;

class LeadCampaignSendTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    private const string CREATE = '
        mutation($input: LeadCampaignInput!) {
            createLeadCampaign(input: $input) {
                campaign { id status channel scheduled_at total_recipients template_name }
                audience { eligible_count excluded { lead_id people_id reason } unmatched_files }
            }
        }
    ';

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function person(Companies $company, ?string $email = null): People
    {
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->contacts()->delete();
        if ($email !== null) {
            $person->addEmail($email);
        }

        return $person;
    }

    private function lead(Companies $company, string $phone): Lead
    {
        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create();
        $lead->people->contacts()->whereIn('contacts_types_id', Contact::PHONE_TYPES)->delete();
        $lead->people->addPhone($phone);

        return $lead;
    }

    private function data(TestResponse $response, string $field): array
    {
        $response->assertSuccessful();
        $this->assertNull($response->json('errors'), json_encode($response->json()));

        return $response->json('data.' . $field);
    }

    private function errorOf(TestResponse $response): string
    {
        $message = $response->json('errors.0.message');
        $this->assertNotNull($message, json_encode($response->json()));

        return $message;
    }

    public function testThePreviewSaysWhoGetsItAndWhoDoesNotAndWritesNothing(): void
    {
        $company = $this->company();
        $reachable = $this->person($company, 'reach-' . uniqid() . '@example.com');
        $noEmail = $this->person($company);
        $foreign = $this->person(Companies::factory()->create(), 'foreign-' . uniqid() . '@example.com');
        $before = Campaign::query()->where('companies_id', $company->getId())->count();

        $audience = $this->data($this->graphQL('
            query($input: LeadCampaignInput!) {
                leadCampaignAudience(input: $input) { eligible_count excluded { people_id reason } }
            }
        ', ['input' => [
            'people_ids' => [$reachable->getId(), $noEmail->getId(), $foreign->getId()],
            'message' => 'Hello',
        ]]), 'leadCampaignAudience');

        $this->assertSame(1, $audience['eligible_count']);
        $reasons = array_column($audience['excluded'], 'reason', 'people_id');
        $this->assertSame('no_contact_info', $reasons[(string) $noEmail->getId()]);
        $this->assertSame('not_found', $reasons[(string) $foreign->getId()]);
        $this->assertSame($before, Campaign::query()->where('companies_id', $company->getId())->count());
    }

    public function testCreatesACampaignToPeopleWithTheirOwnValuesAndFiles(): void
    {
        Queue::fake();
        $company = $this->company();
        $plain = $this->person($company, 'plain-' . uniqid() . '@example.com');
        $own = $this->person($company, 'own-' . uniqid() . '@example.com');

        $result = $this->data($this->graphQL(self::CREATE, ['input' => [
            'people_ids' => [$plain->getId()],
            'people' => [[
                'people_id' => $own->getId(),
                'variables' => ['Saludo' => 'Hola'],
                'attachment_urls' => ['https://x.test/own.pdf'],
            ]],
            'subject' => 'News',
            'message' => 'Hello',
            'attachment_urls' => ['https://x.test/shared.pdf'],
        ]]), 'createLeadCampaign');

        $this->assertSame(CampaignStatusEnum::SENDING->value, $result['campaign']['status']);
        $this->assertSame(2, $result['campaign']['total_recipients']);
        $this->assertSame(2, $result['audience']['eligible_count']);

        $campaign = Campaign::query()->whereKey($result['campaign']['id'])->firstOrFail();
        $this->assertSame(['https://x.test/shared.pdf'], $campaign->attachment_urls);
        $ownRow = $campaign->recipients()->where('peoples_id', $own->getId())->firstOrFail();
        $this->assertSame(['Saludo' => 'Hola'], $ownRow->variables);
        $this->assertSame(['https://x.test/own.pdf'], $ownRow->attachment_urls);
        Queue::assertPushed(ProcessLeadCampaignJob::class);
    }

    public function testCreatesAnSmsCampaignToLeads(): void
    {
        Queue::fake();
        $company = $this->company();
        $lead = $this->lead($company, '+1305555' . random_int(1000, 9999));

        $result = $this->data($this->graphQL(self::CREATE, ['input' => [
            'lead_ids' => [$lead->getId()],
            'channel' => 'sms',
            'message' => 'Hello',
        ]]), 'createLeadCampaign');

        $this->assertSame('sms', $result['campaign']['channel']);
        $campaign = Campaign::query()->whereKey($result['campaign']['id'])->firstOrFail();
        $this->assertSame($lead->getId(), (int) $campaign->recipients()->firstOrFail()->leads_id);
    }

    public function testAScheduledCampaignCanTakeMorePeopleAndThenBeCancelled(): void
    {
        Queue::fake();
        $company = $this->company();
        $first = $this->person($company, 'first-' . uniqid() . '@example.com');
        $later = $this->person($company, 'later-' . uniqid() . '@example.com');

        $created = $this->data($this->graphQL(self::CREATE, ['input' => [
            'people_ids' => [$first->getId()],
            'message' => 'Hello',
            'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
        ]]), 'createLeadCampaign');
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $created['campaign']['status']);
        $id = $created['campaign']['id'];

        $added = $this->data($this->graphQL('
            mutation($id: ID!, $people: [LeadCampaignPersonInput!]) {
                addPeopleToLeadCampaign(id: $id, people: $people) {
                    added already_in_campaign campaign { total_recipients }
                }
            }
        ', ['id' => $id, 'people' => [
            ['people_id' => $later->getId(), 'variables' => ['Saludo' => 'Hola']],
            ['people_id' => $first->getId()],
        ]]), 'addPeopleToLeadCampaign');
        $this->assertSame(1, $added['added']);
        $this->assertSame([(string) $first->getId()], $added['already_in_campaign']);
        $this->assertSame(2, $added['campaign']['total_recipients']);

        $cancelled = $this->data($this->graphQL('
            mutation($id: ID!) { cancelLeadCampaign(id: $id) { status } }
        ', ['id' => $id]), 'cancelLeadCampaign');
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $cancelled['status']);

        $campaign = Campaign::query()->whereKey($id)->firstOrFail();
        $this->assertSame(0, $campaign->recipients()->where('status', CampaignRecipientStatusEnum::PENDING->value)->count());
        $this->assertSame(2, $campaign->recipients()->where('reason', 'cancelled')->count());

        $again = $this->graphQL('mutation($id: ID!) { cancelLeadCampaign(id: $id) { status } }', ['id' => $id]);
        $this->assertStringContainsString('Only a scheduled campaign', $this->errorOf($again));
    }

    public function testTheTestSendGoesToThePersonAskingAndCreatesNothing(): void
    {
        Notification::fake();
        Queue::fake();
        $company = $this->company();
        $person = $this->person($company, 'customer-' . uniqid() . '@example.com');
        $before = Campaign::query()->where('companies_id', $company->getId())->count();

        $test = $this->data($this->graphQL('
            mutation($input: LeadCampaignInput!) {
                sendLeadCampaignTest(input: $input) { sent_to rendered_for { id } }
            }
        ', ['input' => [
            'people' => [['people_id' => $person->getId(), 'variables' => ['Saludo' => 'Hola']]],
            'message' => 'Hello',
        ]]), 'sendLeadCampaignTest');

        $this->assertSame(auth()->user()->email, $test['sent_to']);
        $this->assertSame((string) $person->getId(), $test['rendered_for']['id']);
        $this->assertSame($before, Campaign::query()->where('companies_id', $company->getId())->count());
        Queue::assertNotPushed(ProcessLeadCampaignJob::class);
        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === auth()->user()->email
                && $notification->getData()['Saludo'] === 'Hola',
        );
    }

    public function testAFinishedCampaignIsSentAgainToWhoFailed(): void
    {
        Queue::fake();
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = $this->company()->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = 'email';
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::FAILED->value;
        $campaign->total_recipients = 1;
        $campaign->saveOrFail();
        $failed = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $failed->status = CampaignRecipientStatusEnum::FAILED->value;
        $failed->saveOrFail();

        $result = $this->data($this->graphQL('
            mutation($id: ID!) {
                retryLeadCampaign(id: $id) { retried left_alone { people_id reason } campaign { status failed_count } }
            }
        ', ['id' => $campaign->getId()]), 'retryLeadCampaign');

        $this->assertSame(1, $result['retried']);
        $this->assertSame([], $result['left_alone']);
        $this->assertSame(CampaignStatusEnum::SENDING->value, $result['campaign']['status']);
        $this->assertSame(0, $result['campaign']['failed_count']);
        Queue::assertPushed(ProcessLeadCampaignJob::class);

        $again = $this->graphQL('mutation($id: ID!) { retryLeadCampaign(id: $id) { retried } }', ['id' => $campaign->getId()]);
        $this->assertStringContainsString('finished sending', $this->errorOf($again));
    }

    public function testRefusesWhatCannotBeSent(): void
    {
        Queue::fake();
        $company = $this->company();
        $person = $this->person($company, 'p-' . uniqid() . '@example.com');
        $lead = $this->lead($company, '+1305555' . random_int(1000, 9999));
        $noEmail = $this->person($company);

        $cases = [
            'both audiences' => [['lead_ids' => [$lead->getId()], 'people_ids' => [$person->getId()]], 'one of the two'],
            'sms to people' => [['people_ids' => [$person->getId()], 'channel' => 'sms'], 'email only'],
            'files to leads' => [['lead_ids' => [$lead->getId()], 'attachment_urls' => ['https://x.test/a.pdf']], 'Attachments go out'],
            'past time' => [['people_ids' => [$person->getId()], 'scheduled_at' => now()->subDay()->format('Y-m-d H:i:s')], 'in the future'],
            'unknown template' => [['people_ids' => [$person->getId()], 'template_name' => 'missing-' . uniqid()], 'No template named'],
            'nobody reachable' => [['people_ids' => [$noEmail->getId()]], 'Nobody in this audience'],
        ];

        foreach ($cases as $name => [$input, $expected]) {
            $response = $this->graphQL(self::CREATE, ['input' => [...$input, 'message' => 'Hello']]);
            $this->assertStringContainsString($expected, $this->errorOf($response), $name);
        }

        Queue::assertNotPushed(ProcessLeadCampaignJob::class);
    }
}
