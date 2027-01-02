<?php

declare(strict_types=1);

namespace Tests\GraphQL\Guild;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\CampaignTemplateContext;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\Templates\CreateTemplateTool;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Templates\Support\PlainData;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeLeadEmailBlocks;
use Tests\TestCase;

class LeadCampaignSendTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'social', 'workflow'];

    private const string CREATE = '
        mutation($input: LeadCampaignInput!) {
            createLeadCampaign(input: $input) {
                campaign { id status channel scheduled_at total_recipients template_name }
                audience { eligible_count excluded { lead_id people_id reason } unmatched_files }
            }
        }
    ';

    private const string PREVIEW = '
        query($input: LeadCampaignInput!) {
            leadCampaignPreview(input: $input) { subject html rendered_for { id } unknown_tags }
        }
    ';

    private const string TEST = '
        mutation($input: LeadCampaignInput!) { sendLeadCampaignTest(input: $input) { sent_to } }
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

    /**
     * A campaign row as the job leaves it, without going through a launch. A scheduled one is due tomorrow.
     *
     * @param array<string, mixed> $attributes
     */
    private function campaignRow(Companies $company, CampaignStatusEnum $status, array $attributes = []): Campaign
    {
        $campaign = new Campaign();
        $campaign->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'users_id' => auth()->user()->getId(),
            'channel' => 'email',
            'message' => 'Batch body',
            'status' => $status->value,
            'scheduled_at' => $status === CampaignStatusEnum::SCHEDULED ? now()->addDay() : null,
            'total_recipients' => 0,
            ...$attributes,
        ]);
        $campaign->saveOrFail();

        return $campaign;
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
        Queue::assertPushed(ProcessCampaignJob::class);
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
            mutation($id: ID!) { cancelLeadCampaign(id: $id) { status skipped_count } }
        ', ['id' => $id]), 'cancelLeadCampaign');
        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $cancelled['status']);
        $this->assertSame(2, $cancelled['skipped_count']);

        $campaign = Campaign::query()->whereKey($id)->firstOrFail();
        $this->assertSame(0, $campaign->recipients()->where('status', CampaignRecipientStatusEnum::PENDING->value)->count());
        $this->assertSame(2, $campaign->recipients()->where('reason', 'cancelled')->count());

        $again = $this->graphQL('mutation($id: ID!) { cancelLeadCampaign(id: $id) { status } }', ['id' => $id]);
        $this->assertStringContainsString('Only a campaign that has not finished', $this->errorOf($again));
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
        Queue::assertNotPushed(ProcessCampaignJob::class);
        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === auth()->user()->email
                && $notification->getData()['Saludo'] === 'Hola',
        );
    }

    public function testAFinishedCampaignIsSentAgainToWhoFailed(): void
    {
        Queue::fake();
        $campaign = $this->campaignRow($this->company(), CampaignStatusEnum::FAILED);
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
        Queue::assertPushed(ProcessCampaignJob::class);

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
            'a server file' => [['people_ids' => [$person->getId()], 'attachment_urls' => ['/etc/passwd']], 'http(s) links'],
            'a server file for one person' => [
                ['people' => [['people_id' => $person->getId(), 'attachment_urls' => ['file:///etc/passwd']]]],
                'http(s) links',
            ],
        ];

        foreach ($cases as $name => [$input, $expected]) {
            $response = $this->graphQL(self::CREATE, ['input' => [...$input, 'message' => 'Hello']]);
            $this->assertStringContainsString($expected, $this->errorOf($response), $name);
        }

        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testPeopleAddedToACampaignThatPairedFilesMustBringTheirOwn(): void
    {
        Queue::fake();
        $company = $this->company();
        $withFile = $this->person($company, 'with-file-' . uniqid() . '@example.com');
        $withoutFile = $this->person($company, 'no-file-' . uniqid() . '@example.com');
        $campaign = $this->campaignRow(
            $company,
            CampaignStatusEnum::SCHEDULED,
            ['criteria' => ['attachment_match_field' => 'account_number']],
        );

        $added = $this->data($this->graphQL('
            mutation($id: ID!, $people: [LeadCampaignPersonInput!]) {
                addPeopleToLeadCampaign(id: $id, people: $people) {
                    added audience { excluded { people_id reason } }
                }
            }
        ', ['id' => $campaign->getId(), 'people' => [
            ['people_id' => $withFile->getId(), 'attachment_urls' => ['https://x.test/statement.pdf']],
            ['people_id' => $withoutFile->getId()],
        ]]), 'addPeopleToLeadCampaign');

        $this->assertSame(1, $added['added']);
        $reasons = array_column($added['audience']['excluded'], 'reason', 'people_id');
        $this->assertSame('missing_attachment', $reasons[(string) $withoutFile->getId()]);
        $this->assertSame(
            [$withFile->getId()],
            $campaign->recipients()->pluck('peoples_id')->map(static fn (mixed $id): int => (int) $id)->all(),
        );
    }

    public function testATestSendToNobodyReachableSendsNothing(): void
    {
        Notification::fake();
        $noEmail = $this->person($this->company());

        $response = $this->graphQL('
            mutation($input: LeadCampaignInput!) { sendLeadCampaignTest(input: $input) { sent_to } }
        ', ['input' => ['people_ids' => [$noEmail->getId()], 'message' => 'Hello']]);

        $this->assertStringContainsString('Nobody in this audience can be emailed', $this->errorOf($response));
        Notification::assertNothingSent();
    }

    public function testALeadCampaignTestRendersWithTheLead(): void
    {
        Notification::fake();
        $lead = $this->lead($this->company(), '+1305555' . random_int(1000, 9999));
        $lead->people->contacts()->whereNotIn('contacts_types_id', Contact::PHONE_TYPES)->delete();
        $lead->people->addEmail('lead-test-' . uniqid() . '@example.com');

        $this->data($this->graphQL('
            mutation($input: LeadCampaignInput!) { sendLeadCampaignTest(input: $input) { sent_to } }
        ', ['input' => ['lead_ids' => [$lead->getId()], 'message' => 'Hello']]), 'sendLeadCampaignTest');

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => (int) ($notification->getData()['lead']['id'] ?? 0) === $lead->getId(),
        );
    }

    public function testAnIdWithTrailingCharactersReachesNoCampaign(): void
    {
        $campaign = $this->campaignRow($this->company(), CampaignStatusEnum::SCHEDULED);

        $response = $this->graphQL(
            'mutation($id: ID!) { cancelLeadCampaign(id: $id) { status } }',
            ['id' => $campaign->getId() . 'abc'],
        );

        $this->assertStringContainsString('No campaign', $this->errorOf($response));
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $campaign->refresh()->status);
    }

    public function testAnAppKeyCannotReachAnotherCompanysCampaign(): void
    {
        $other = Companies::factory()->create();
        $campaign = $this->campaignRow($other, CampaignStatusEnum::SCHEDULED);

        $response = $this->graphQL(
            'mutation($id: ID!) { cancelLeadCampaign(id: $id) { status } }',
            ['id' => $campaign->getId()],
            [],
            [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => app(Apps::class)->keys()->first()->client_secret_id],
        );

        $this->assertStringContainsString('No campaign', $this->errorOf($response));
        $this->assertSame(CampaignStatusEnum::SCHEDULED->value, $campaign->refresh()->status);
    }

    public function testAMatchFieldWithNoFilesDoesNotMakeLaterPeopleBringFiles(): void
    {
        Queue::fake();
        $company = $this->company();
        $first = $this->person($company, 'first-' . uniqid() . '@example.com');
        $later = $this->person($company, 'later-' . uniqid() . '@example.com');

        $created = $this->data($this->graphQL(self::CREATE, ['input' => [
            'people_ids' => [$first->getId()],
            'message' => 'Hello',
            'attachment_match_field' => 'account_number',
            'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
        ]]), 'createLeadCampaign');

        $added = $this->data($this->graphQL('
            mutation($id: ID!, $people_ids: [ID!]) { addPeopleToLeadCampaign(id: $id, people_ids: $people_ids) { added } }
        ', ['id' => $created['campaign']['id'], 'people_ids' => [$later->getId()]]), 'addPeopleToLeadCampaign');

        $this->assertSame(1, $added['added']);
    }

    public function testTagsAreFilledInForEachEmailRecipientAndInTheHistory(): void
    {
        Notification::fake();
        $company = $this->company();
        $ana = $this->named($this->person($company, 'ana-' . uniqid() . '@example.com'), "Ana O'Neil");
        $luis = $this->named($this->person($company, 'luis-' . uniqid() . '@example.com'), '<b>Luis</b>');

        $this->data($this->graphQL(self::CREATE, ['input' => [
            'people_ids' => [$luis->getId()],
            'people' => [['people_id' => $ana->getId(), 'variables' => ['Saludo' => 'Hola']]],
            'subject' => 'News for {{ people.firstname }}',
            'template_name' => $this->template($company),
            'message' => "{{ Saludo ?? 'Hi' }} {{ people.firstname }}, from {{ company.name }}",
        ]]), 'createLeadCampaign');

        $sent = $this->sentEmails();
        $anaMail = $sent[$ana->getEmails()->first()->value];
        $luisMail = $sent[$luis->getEmails()->first()->value];

        $this->assertSame("News for Ana O'Neil", $anaMail->getSubject());
        $this->assertStringContainsString('Hola Ana O&#039;Neil', $anaMail->getData()['content']);
        $this->assertStringContainsString('Hi &lt;b&gt;Luis&lt;/b&gt;', $luisMail->getData()['content']);
        $this->assertStringContainsString('Hi &lt;b&gt;Luis', $luisMail->getEmailContent());
        $this->assertStringNotContainsString('<b>Luis', $luisMail->getEmailContent());

        $history = $ana->findOrCreateDefaultChannel()->messages()->get()
            ->map(static fn (Message $message): string => $message->contentText())
            ->implode('|');
        $this->assertStringContainsString("Hola Ana O'Neil, from", $history);
        $this->assertStringNotContainsString('{{', $history);
    }

    public function testTagsAreFilledInForEachText(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection(number: '+18095550800');
        $lead = $this->lead($this->company(), '+1305555' . random_int(1000, 9999));
        $this->named($lead->people, "Ana O'Neil");

        $this->data($this->graphQL(self::CREATE, ['input' => [
            'lead_ids' => [$lead->getId()],
            'channel' => 'sms',
            'message' => 'Hi {{ people.firstname }}, about {{ lead.title }}',
        ]]), 'createLeadCampaign');

        $this->assertSame(["Hi Ana O'Neil, about {$lead->title}"], array_column($transport->sent, 'text'));
    }

    public function testATextIsNotSentWhenItsSubjectCannotBeFilledIn(): void
    {
        $transport = $this->useFakeProvider();
        $this->defaultSmsConnection(number: '+18095550800');
        $fills = $this->lead($this->company(), '+1305555' . random_int(1000, 5999));
        $this->named($fills->people, '2020-01-01');
        $fails = $this->lead($this->company(), '+1305555' . random_int(6000, 9999));
        $this->named($fails->people, 'Ana');

        $this->data($this->graphQL(self::CREATE, ['input' => [
            'lead_ids' => [$fills->getId(), $fails->getId()],
            'channel' => 'sms',
            'subject' => '{{ people.firstname|date }}',
            'message' => 'Hi {{ people.firstname }}',
        ]]), 'createLeadCampaign');

        $this->assertSame(['Hi 2020-01-01'], array_column($transport->sent, 'text'));
        $this->assertSame(
            CampaignRecipientStatusEnum::FAILED->value,
            CampaignRecipient::query()->where('leads_id', $fails->getId())->firstOrFail()->status
        );
    }

    public function testATagThatCannotBeReadIsRefusedEverywhere(): void
    {
        Notification::fake();
        Queue::fake();
        $person = $this->person($this->company(), 'tag-' . uniqid() . '@example.com');
        $before = Campaign::query()->where('companies_id', $this->company()->getId())->count();
        $inputs = [
            'left open' => ['message' => 'Hi {{ people.firstname'],
            'raw output' => ['message' => 'Hi {{ people.firstname|raw }}'],
            'a blade call' => ['message' => 'Hi {{ $people->getName() }}'],
            'in the subject' => ['message' => 'Hi', 'subject' => 'For {{ people. }}'],
        ];

        foreach ($inputs as $name => $input) {
            foreach ([self::PREVIEW, self::TEST, self::CREATE] as $operation) {
                $response = $this->graphQL($operation, ['input' => ['people_ids' => [$person->getId()], ...$input]]);
                $this->assertStringContainsString('cannot be filled in', $this->errorOf($response), $name);
            }
        }

        $this->assertSame($before, Campaign::query()->where('companies_id', $this->company()->getId())->count());
        Notification::assertNothingSent();
    }

    public function testThePreviewTheTestAndTheRealSendAreTheSameEmail(): void
    {
        $company = $this->company();
        $lead = $this->lead($company, '+1305555' . random_int(1000, 9999));
        $lead->people->contacts()->whereNotIn('contacts_types_id', Contact::PHONE_TYPES)->delete();
        $lead->people->addEmail('same-lead-' . uniqid() . '@example.com');
        $person = $this->person($company, 'same-person-' . uniqid() . '@example.com');

        $audiences = [
            'lead' => [['lead_ids' => [$lead->getId()]], $lead->people],
            'people' => [['people_ids' => [$person->getId()]], $person],
        ];

        $template = $this->template($company);

        foreach ($audiences as $name => [$audience, $recipient]) {
            $this->named($recipient, 'Ana');
            $input = [
                ...$audience,
                'subject' => 'For {{ people.firstname }}',
                'message' => 'Hi {{ people.firstname }}',
                'template_name' => $template,
            ];

            $preview = $this->data($this->graphQL(self::PREVIEW, ['input' => $input]), 'leadCampaignPreview');
            $this->assertSame((string) $recipient->getId(), $preview['rendered_for']['id']);
            $this->assertSame('For Ana', $preview['subject']);
            $this->assertStringContainsString('Hi Ana', $preview['html']);

            Notification::fake();
            $this->data($this->graphQL(self::TEST, ['input' => $input]), 'sendLeadCampaignTest');
            $test = $this->sentEmails()[auth()->user()->email];

            Notification::fake();
            $this->data($this->graphQL(self::CREATE, ['input' => $input]), 'createLeadCampaign');
            $real = $this->sentEmails()[$recipient->getEmails()->first()->value];

            $this->assertSame($preview['html'], $this->htmlOf($test), $name . ' test');
            $this->assertSame($preview['html'], $this->htmlOf($real), $name . ' real');
            $this->assertSame($real->getData()['signature'], $test->getData()['signature'], $name . ' sign-off');
        }
    }

    public function testPlaceholdersAreFilledForALeadAndNeverReachACustomerUnfilled(): void
    {
        config(['communication.lead_email_blocks' => FakeLeadEmailBlocks::class]);
        $company = $this->company();
        $lead = $this->lead($company, '+1305555' . random_int(1000, 9999));
        $lead->people->contacts()->whereNotIn('contacts_types_id', Contact::PHONE_TYPES)->delete();
        $lead->people->addEmail('blocks-lead-' . uniqid() . '@example.com');
        $person = $this->person($company, 'blocks-person-' . uniqid() . '@example.com');
        $template = $this->template($company);
        $block = '<b>' . $lead->getId() . '</b>';

        foreach ([
            [['lead_ids' => [$lead->getId()]], $lead->people, true],
            [['people_ids' => [$person->getId()]], $person, false],
        ] as [$audience, $recipient, $isFilled]) {
            $this->named($recipient, 'Ana');
            $input = [
                ...$audience,
                'subject' => 'For {{ people.firstname }} [UNFILLED]',
                'message' => "Hi {{ people.firstname }}\n\n[FILLED]\n\n[UNFILLED]\n\nBye",
                'template_name' => $template,
            ];

            $preview = $this->data($this->graphQL(self::PREVIEW, ['input' => $input]), 'leadCampaignPreview');

            Notification::fake();
            $this->data($this->graphQL(self::CREATE, ['input' => $input]), 'createLeadCampaign');
            $sent = $this->sentEmails()[$recipient->getEmails()->first()->value];

            $this->assertSame('For Ana', $preview['subject']);
            $this->assertSame($preview['html'], $this->htmlOf($sent));
            $this->assertStringContainsString('Hi Ana', $preview['html']);
            $this->assertStringContainsString('Bye', $preview['html']);
            $this->assertStringNotContainsString('FILLED]', $preview['html']);
            $this->assertSame($isFilled, str_contains($preview['html'], $block));
        }
    }

    public function testANameWrittenAsALinkIsNotOneInTheEmail(): void
    {
        Notification::fake();
        $company = $this->company();
        $name = '[Claim](https://evil.example)';
        $person = $this->named($this->person($company, 'link-' . uniqid() . '@example.com'), $name);
        $input = [
            'people_ids' => [$person->getId()],
            'subject' => 'For {{ people.firstname }}',
            'message' => 'Hi {{ people.firstname }}',
            'template_name' => $this->template($company),
        ];

        $preview = $this->data($this->graphQL(self::PREVIEW, ['input' => $input]), 'leadCampaignPreview');
        $this->assertStringContainsString($name, $preview['html']);
        $this->assertStringNotContainsString('href="https://evil', $preview['html']);
        $this->assertSame('For ' . $name, $preview['subject']);

        $this->data($this->graphQL(self::CREATE, ['input' => $input]), 'createLeadCampaign');
        $sent = $this->sentEmails()[$person->getEmails()->first()->value];
        $this->assertSame($preview['html'], $this->htmlOf($sent));
    }

    public function testThePreviewNamesTheTagsThatDoNotExist(): void
    {
        $company = $this->company();
        $other = $this->person($company, 'other-' . uniqid() . '@example.com');
        $field = 'held_by_someone_else_' . uniqid();
        $other->set($field, 'Gold');
        $person = $this->person($company, 'typo-' . uniqid() . '@example.com');
        $person->middlename = null;
        $person->saveOrFail();

        $preview = $this->data($this->graphQL(self::PREVIEW, ['input' => [
            'people' => [['people_id' => $person->getId(), 'variables' => ['Saludo' => 'Hola']]],
            'subject' => '{{ subjct }}',
            'message' => '{{ Saludo }} {{ people.first_name }} {{ people.middlename }} {{ people.dob }} '
                . "{{ people.custom_fields.{$field} }} {{ people.custom_fields.nobody_has_this }} "
                . '{{ people.custom_fields["Owner\'s name"] }} '
                . '{{ lead.title }} {{ company.name }}',
        ]]), 'leadCampaignPreview');

        $this->assertEqualsCanonicalizing(
            [
                'subjct',
                'people.first_name',
                'people.custom_fields.nobody_has_this',
                "people.custom_fields['Owner\\'s name']",
                'lead.title',
            ],
            $preview['unknown_tags']
        );
    }

    public function testCreateRefusesATagThatOnlyFailsWhenFilledIn(): void
    {
        Queue::fake();
        $company = $this->company();
        $person = $this->named($this->person($company, 'date-' . uniqid() . '@example.com'), 'Ana');
        $lead = $this->lead($company, '+1305555' . random_int(1000, 9999));
        $this->named($lead->people, 'Ana');
        $before = Campaign::query()->where('companies_id', $company->getId())->count();
        $bad = 'Hi {{ people.firstname|date }}';

        foreach ([
            ['people_ids' => [$person->getId()], 'message' => $bad],
            ['people_ids' => [$person->getId()], 'message' => 'Hi', 'subject' => $bad],
            ['lead_ids' => [$lead->getId()], 'channel' => 'sms', 'message' => $bad],
        ] as $input) {
            $response = $this->graphQL(self::CREATE, ['input' => $input]);
            $this->assertStringContainsString('cannot be filled in', $this->errorOf($response));
        }

        $this->assertSame($before, Campaign::query()->where('companies_id', $company->getId())->count());
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testCreateRefusesAMessageThatComesOutEmpty(): void
    {
        Queue::fake();
        $company = $this->company();
        $person = $this->person($company, 'blank-' . uniqid() . '@example.com');
        $person->middlename = null;
        $person->saveOrFail();

        $response = $this->graphQL(self::CREATE, ['input' => [
            'people_ids' => [$person->getId()],
            'message' => '{{ people.middlename }}',
        ]]);

        $this->assertStringContainsString('empty for this recipient', $this->errorOf($response));
        $this->assertFalse(Campaign::query()->where('companies_id', $company->getId())->exists());
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testThePreviewWorksWithOnlyTheProjectKeyAndSavesNothing(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $noEmail = $this->person($company);
        $person = $this->named($this->person($company, 'key-' . uniqid() . '@example.com'), 'Ana');
        $appKey = app(Apps::class)->keys()->first();
        $keyCompany = $appKey->user->getCurrentCompany();
        foreach ([$noEmail, $person] as $row) {
            $row->forceFill(['companies_id' => $keyCompany->getId()])->saveQuietly();
        }
        $template = $this->template($keyCompany);
        $counts = static fn (): array => [
            Campaign::query()->count(),
            CampaignRecipient::query()->count(),
            Delivery::query()->count(),
            Request::query()->count(),
            Message::query()->count(),
        ];
        $before = $counts();

        auth()->guard()->forgetUser();
        $preview = $this->data($this->graphQL(
            self::PREVIEW,
            ['input' => [
                'people_ids' => [$noEmail->getId(), $person->getId()],
                'message' => 'Hi {{ people.firstname }}',
                'template_name' => $template,
            ]],
            [],
            [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $appKey->client_secret_id],
        ), 'leadCampaignPreview');

        $this->assertSame((string) $person->getId(), $preview['rendered_for']['id']);
        $this->assertStringContainsString('Hi Ana', $preview['html']);
        $this->assertSame($before, $counts());
        Notification::assertNothingSent();
    }

    public function testThePreviewIsForEmailToSomeoneReachable(): void
    {
        $lead = $this->lead($this->company(), '+1305555' . random_int(1000, 9999));
        $noEmail = $this->person($this->company());

        $sms = $this->graphQL(self::PREVIEW, ['input' => [
            'lead_ids' => [$lead->getId()],
            'channel' => 'sms',
            'message' => 'Hi',
        ]]);
        $nobody = $this->graphQL(self::PREVIEW, ['input' => ['people_ids' => [$noEmail->getId()], 'message' => 'Hi']]);

        $this->assertStringContainsString('email campaigns', $this->errorOf($sms));
        $this->assertStringContainsString('Nobody in this audience can be emailed', $this->errorOf($nobody));
    }

    public function testTheFirstRecipientIsFoundPastAnUnreachableChunk(): void
    {
        $company = $this->company();
        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $ids[] = $this->person($company)->getId();
        }
        $reachable = $this->person($company, 'late-' . uniqid() . '@example.com');

        $preview = $this->data($this->graphQL(self::PREVIEW, ['input' => [
            'people_ids' => [$reachable->getId(), ...$ids],
            'message' => 'Hi',
        ]]), 'leadCampaignPreview');

        $this->assertSame((string) $reachable->getId(), $preview['rendered_for']['id']);
    }

    public function testEveryVariableListedExistsWhereItSaysItDoes(): void
    {
        Notification::fake();
        $company = $this->company();
        $lead = $this->lead($company, '+1305555' . random_int(1000, 9999));
        $lead->people->contacts()->whereNotIn('contacts_types_id', Contact::PHONE_TYPES)->delete();
        $lead->people->addEmail('vars-' . uniqid() . '@example.com');
        $field = 'campaign_field_' . uniqid();
        $lead->people->set($field, 'Gold');

        $listed = array_column($this->variables('lead'), null, 'name');
        $this->assertTrue($listed["people.custom_fields.{$field}"]['in_message']);
        $this->assertFalse($listed['content']['in_message']);
        $this->assertArrayNotHasKey('lead.title', array_column($this->variables('people'), null, 'name'));

        // The company's other people hold the other custom fields, so only this one is on the lead.
        $inTemplate = array_filter(
            array_keys($listed),
            static fn (string $name): bool => ! str_starts_with($name, 'people.custom_fields')
                || $name === "people.custom_fields.{$field}"
        );
        $this->data($this->graphQL(self::TEST, ['input' => [
            'lead_ids' => [$lead->getId()],
            'message' => "{{ people.custom_fields.{$field} }}",
        ]]), 'sendLeadCampaignTest');
        $mail = $this->sentEmails()[auth()->user()->email];
        $this->assertStringContainsString('Gold', $mail->getData()['content']);

        // `user_signature` is there only when the sender has one.
        $data = PlainData::from([...$mail->getData(), 'user_signature' => $mail->getData()['user_signature'] ?? '']);
        foreach ($inTemplate as $name) {
            $this->assertTrue(Arr::has($data, $name), $name);
        }

        $campaign = $this->campaignRow($company, CampaignStatusEnum::SCHEDULED);
        $userData = [
            ...CampaignTemplateContext::forUser($campaign, auth()->user()),
            CampaignContent::UNSUBSCRIBE_VARIABLE => '#',
        ];
        foreach ($this->variables('user') as $variable) {
            $this->assertFalse($variable['in_message']);
            $this->assertTrue(Arr::has($userData, $variable['name']), $variable['name']);
        }

        $unknown = $this->graphQL('{ campaignVariables(recipient_type: "robots") { name } }');
        $this->assertStringContainsString('lead, people or user', $this->errorOf($unknown));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function variables(string $recipientType): array
    {
        return $this->data($this->graphQL('
            query($type: String!) {
                campaignVariables(recipient_type: $type) { name label example in_message in_template }
            }
        ', ['type' => $recipientType]), 'campaignVariables');
    }

    /**
     * Prints what the campaign and the lead decide, so a test and a real send that differ show it.
     */
    private function template(Companies $company): string
    {
        $name = 'campaign-' . uniqid();
        $created = new CreateTemplateTool()
            ->withContext(app(Apps::class), $company, auth()->user())
            ->__invoke(
                name: $name,
                html: '<div>{{ content|raw }}</div>{% if signature %}<p>{{ company.name }}</p>{% endif %}<i>{{ lead.id }}</i>'
            );
        $this->assertTrue($created['success'], json_encode($created));

        return $name;
    }

    private function named(People $person, string $firstname): People
    {
        $person->firstname = $firstname;
        $person->saveOrFail();

        return $person;
    }

    /**
     * @return array<string, Blank>  by the address each went to
     */
    private function sentEmails(): array
    {
        $sent = [];
        Notification::assertSentOnDemand(
            Blank::class,
            function (Blank $notification, array $channels, object $notifiable) use (&$sent): bool {
                $sent[$notifiable->routes['mail']] = $notification;

                return true;
            }
        );

        return $sent;
    }

    private function htmlOf(Blank $notification): string
    {
        return view('emails.layout', ['html' => $notification->getEmailContent()])->render();
    }
}
