<?php

declare(strict_types=1);

namespace Tests\Guild\Campaigns;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Delivery\LeadPeopleCampaignDelivery;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\Neuron\Tools\Templates\CreateTemplateTool;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\MakesAgents;
use Tests\Traits\MakesTemplates;

class ProcessCampaignJobTest extends TestCase
{
    use DatabaseTransactions;
    use MakesAgents;
    use MakesTemplates;

    protected array $connectionsToTransact = ['mysql', 'crm', 'social', 'ecosystem', 'intelligence', 'workflow'];

    private function campaignFor(Companies $company, string $channel, ?string $subject = null): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = app(Apps::class)->getId();
        $campaign->companies_id = $company->getId();
        $campaign->users_id = auth()->user()->getId();
        $campaign->channel = $channel;
        $campaign->subject = $subject;
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::SENDING->value;
        $campaign->total_recipients = 0;
        $campaign->saveOrFail();

        return $campaign;
    }

    private function addRecipient(Campaign $campaign, Lead $lead): CampaignRecipient
    {
        $recipient = new CampaignRecipient();
        $recipient->apps_id = $campaign->apps_id;
        $recipient->companies_id = $campaign->companies_id;
        $recipient->lead_campaigns_id = $campaign->getId();
        $recipient->leads_id = $lead->getId();
        $recipient->peoples_id = (int) $lead->people_id;
        $recipient->status = CampaignRecipientStatusEnum::PENDING->value;
        $recipient->saveOrFail();

        return $recipient;
    }

    private function addPeopleRecipient(Campaign $campaign, People $people): CampaignRecipient
    {
        $recipient = new CampaignRecipient();
        $recipient->apps_id = $campaign->apps_id;
        $recipient->companies_id = $campaign->companies_id;
        $recipient->lead_campaigns_id = $campaign->getId();
        $recipient->leads_id = null;
        $recipient->peoples_id = $people->getId();
        $recipient->status = CampaignRecipientStatusEnum::PENDING->value;
        $recipient->saveOrFail();

        return $recipient;
    }

    public function testSendsToEligibleRecipientAndFinalizesCampaign(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        // Clear factory-seeded contacts so the resolved destination is deterministic.
        $lead->people->contacts()->delete();
        $lead->people->addEmail('reachable@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $recipient = $this->addRecipient($campaign, $lead);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $recipient->refresh()->status);
        $this->assertSame('reachable@example.com', $recipient->destination);
        $campaign->refresh();
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->status);

        // Per-customer audit note lands in the lead's timeline, attributed to the manager (human),
        // not the AI — sender_type 'user', body carries the campaign message.
        $note = Message::query()
            ->where('companies_id', $company->getId())
            ->where('sender_type', 'user')
            ->whereJsonContains('message->from_ia', false)
            ->latest('id')
            ->first();
        $this->assertNotNull($note, 'Expected a manager-attributed audit note for the batch send');
        $this->assertStringContainsString('Batch body', $note->contentText());
    }

    public function testSkipsRecipientFlaggedDoNotContact(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->addEmail('blocked@example.com');
        $lead->set('do_not_contact', 1);

        $campaign = $this->campaignFor($company, 'email');
        $recipient = $this->addRecipient($campaign, $lead);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $recipient->refresh()->status);
        $this->assertSame('do_not_contact', $recipient->reason);
        $this->assertSame(1, $campaign->refresh()->skipped_count);
        Notification::assertNothingSent();
    }

    public function testAnAgentGrantedSigningSignsLeadAndPeopleRecipientsAsTheManagerFromTheCompanysData(): void
    {
        $signatures = $this->runSignatureCampaign(agentSigns: true);

        foreach (['signed-lead@example.com', 'signed-people@example.com'] as $recipient) {
            $this->assertStringContainsString(e(auth()->user()->fullName()), $signatures[$recipient]);
            $this->assertStringContainsString('207-555-0100', $signatures[$recipient]);
            $this->assertStringNotContainsString('Campaign Manager', $signatures[$recipient]);
        }
    }

    public function testACompanyWithNothingOfItsOwnSignsRecipientsWithTheSignatureTheManagerSaved(): void
    {
        $signatures = $this->runSignatureCampaign(agentSigns: true, companyHasOwnData: false);

        $this->assertStringContainsString('Campaign Manager', $signatures['signed-lead@example.com']);
        $this->assertStringContainsString('Campaign Manager', $signatures['signed-people@example.com']);
    }

    public function testAnAgentWithoutTheSigningGrantSendsUnsigned(): void
    {
        $signatures = $this->runSignatureCampaign(agentSigns: false);

        $this->assertSame(['signed-lead@example.com' => '', 'signed-people@example.com' => ''], $signatures);
    }

    /**
     * The manager has a signature for the company either way; only the sending agent's grant differs.
     *
     * @return array<string, string> recipient => the user_signature its email carried
     */
    private function runSignatureCampaign(bool $agentSigns, bool $companyHasOwnData = true): array
    {
        Notification::fake();
        $company = Companies::factory()->create($companyHasOwnData ? ['phone' => '207-555-0100'] : [
            'address' => null,
            'address_2' => null,
            'city' => null,
            'state' => null,
            'zip' => null,
            'phone' => null,
            'website' => null,
        ]);
        $manager = auth()->user();
        $manager->set(UserEmailSignature::companySettingKey($company), [
            'append' => true,
            'text' => "Campaign Manager\nRegional Sales",
        ]);

        try {
            $lead = Lead::factory()
                ->withAppId(app(Apps::class)->getId())
                ->withCompanyId($company->getId())
                ->withUserId($manager->getId())
                ->create();
            $lead->people->contacts()->delete();
            $lead->people->addEmail('signed-lead@example.com');

            $person = People::factory()
                ->withAppId(app(Apps::class)->getId())
                ->withCompanyId($company->getId())
                ->withUserId($manager->getId())
                ->create();
            $person->addEmail('signed-people@example.com');

            $campaign = $this->campaignFor($company, 'email', 'Hello');
            $campaign->criteria = ['agents_id' => $this->makeSigningAgent($company, $agentSigns)->getId()];
            $campaign->saveOrFail();
            $this->addRecipient($campaign, $lead);
            $this->addPeopleRecipient($campaign, $person);

            new ProcessCampaignJob(app(Apps::class), $campaign)->handle();
        } finally {
            $manager->del(UserEmailSignature::companySettingKey($company));
        }

        $signatures = [];
        Notification::assertSentOnDemand(
            Blank::class,
            function (Blank $notification, array $channels, object $notifiable) use (&$signatures): bool {
                $signatures[$notifiable->routes['mail']] = (string) ($notification->getData()['user_signature'] ?? '');

                return true;
            }
        );
        ksort($signatures);

        return $signatures;
    }

    public function testMixedCampaignSendsBothLeadAndPeopleOnlyRecipients(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('lead-recipient@example.com');

        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->addEmail('people-recipient@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $leadRecipient = $this->addRecipient($campaign, $lead);
        $peopleRecipient = $this->addPeopleRecipient($campaign, $person);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $leadRecipient->refresh()->status);
        $this->assertSame('lead-recipient@example.com', $leadRecipient->destination);

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $peopleRecipient->refresh()->status);
        $this->assertSame('people-recipient@example.com', $peopleRecipient->destination);

        $campaign->refresh();
        $this->assertSame(2, $campaign->sent_count);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->status);

        // The people-only recipient leaves a note on the PERSON's own timeline — never
        // RecordLeadNoteAction, since there is no lead behind that recipient.
        $peopleNote = Message::query()
            ->where('companies_id', $company->getId())
            ->whereHas(
                'appModuleMessage',
                fn ($q) => $q->where('system_modules', People::class)->where('entity_id', $person->getId()),
            )
            ->latest('id')
            ->first();
        $this->assertNotNull($peopleNote, 'Expected an audit note on the person for the people-only send');
        $this->assertStringContainsString('Batch body', $peopleNote->contentText());
    }

    public function testSentEmailIsSavedOnTheEntityEmailChannelForLeadAndPeopleRecipients(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $leadEmail = 'lead-history-' . uniqid() . '@example.com';
        $lead->people->addEmail($leadEmail);

        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $peopleEmail = 'people-history-' . uniqid() . '@example.com';
        $person->addEmail($peopleEmail);

        $campaign = $this->campaignFor($company, 'email', 'Spring offer');
        $this->addRecipient($campaign, $lead);
        $this->addPeopleRecipient($campaign, $person);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        // A lead's email is the person's conversation: it is filed on the address, kept on the
        // lead's history and on the person's whole conversation.
        $leadMessage = $this->assertCampaignEmailOnConversation($lead->people, $leadEmail);
        $this->assertSame(
            [$leadMessage->getId()],
            Channel::query()
                ->where('slug', new LeadChannelService()->slugFor($lead))
                ->sole()
                ->messages()
                ->pluck('messages.id')
                ->all(),
            'the lead keeps what was sent during it'
        );

        $this->assertCampaignEmailOnConversation($person, $peopleEmail);
    }

    private function assertCampaignEmailOnConversation(People $person, string $email): Message
    {
        $channel = Channel::query()
            ->where('entity_namespace', People::class)
            ->where('entity_id', $person->getId())
            ->where('slug', SessionChannelService::createChannelSlug('email', $email))
            ->first();
        $this->assertNotNull($channel, "Expected the email conversation of person #{$person->getId()}");

        /** @var Message|null $message */
        $message = $channel->messages()->latest('messages.id')->first();
        $this->assertNotNull($message, 'Expected the sent campaign email on the channel');
        $this->assertStringContainsString('Batch body', $message->contentText());
        $this->assertSame('Spring offer', $message->get('title'));
        $this->assertFalse((bool) $message->message['from_ia'], 'A campaign is sent by the manager, not the AI');
        $this->assertTrue(
            Channel::query()
                ->where('slug', new PeopleChannelService()->slugFor($person))
                ->sole()
                ->messages()
                ->where('messages.id', $message->getId())
                ->exists(),
            'the person keeps their whole conversation'
        );

        return $message;
    }

    public function testPeopleRecipientGetsItsOwnAttachmentsAndVariablesOnTopOfTheCampaignOnes(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create(['firstname' => 'Adimedys']);
        $person->addEmail('certificate@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Certificado');
        $campaign->attachment_urls = ['https://example.test/shared.pdf'];
        $campaign->saveOrFail();

        $recipient = $this->addPeopleRecipient($campaign, $person);
        $recipient->attachment_urls = ['https://example.test/PA1.pdf', 'https://example.test/shared.pdf'];
        $recipient->variables = ['Saludo' => 'Hola', 'company' => 'OVERRIDE'];
        $recipient->saveOrFail();

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::SENT->value, $recipient->refresh()->status);
        Notification::assertSentOnDemand(
            Blank::class,
            function (Blank $notification, array $channels, object $notifiable): bool {
                $this->assertSame(
                    ['https://example.test/shared.pdf', 'https://example.test/PA1.pdf'],
                    $notification->pathAttachment
                );
                $data = $notification->getData();
                $this->assertSame('Hola', $data['Saludo']);
                $this->assertInstanceOf(People::class, $data['people']);
                $this->assertSame('Adimedys', $data['people']->firstname);
                $this->assertInstanceOf(Companies::class, $data['company']);

                return $notifiable->routes['mail'] === 'certificate@example.com';
            }
        );
    }

    public function testPeopleRecipientWithoutOwnAttachmentsSendsTheCampaignOnesOnly(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->addEmail('shared-only@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Certificado');
        $campaign->attachment_urls = ['https://example.test/shared.pdf'];
        $campaign->saveOrFail();
        $this->addPeopleRecipient($campaign, $person);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification, array $channels, object $notifiable): bool => $notification->pathAttachment === ['https://example.test/shared.pdf']
                && $notifiable->routes['mail'] === 'shared-only@example.com'
        );
    }

    public function testARowAnotherWorkerHoldsIsNotSentAgain(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('held@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $recipient = $this->addRecipient($campaign, $lead);
        $recipient->status = CampaignRecipientStatusEnum::SENDING->value;
        $recipient->claimed_at = now();
        $recipient->saveOrFail();

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $recipient->refresh()->status);
        Notification::assertNothingSent();
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
    }

    public function testASkippedRecipientKeepsItsReasonAndNothingIsSentToIt(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();

        $campaign = $this->campaignFor($company, 'email');
        $recipient = $this->addRecipient($campaign, $lead);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $recipient->refresh()->status);
        $this->assertSame('no_deliverable_contact', $recipient->reason);
        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
    }

    public function testACancelledCampaignSendsNothingMoreAndSkipsTheRestOfTheClaim(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $recipients = [];
        foreach (['first@example.com', 'second@example.com'] as $address) {
            $lead = Lead::factory()
                ->withAppId(app(Apps::class)->getId())
                ->withCompanyId($company->getId())
                ->withUserId(auth()->user()->getId())
                ->create();
            $lead->people->contacts()->delete();
            $lead->people->addEmail($address);
            $recipients[] = $this->addRecipient($campaign, $lead);
        }
        $claimed = CampaignClaims::claim($campaign, 2);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::CANCELLED->value]);

        $sent = new LeadPeopleCampaignDelivery($campaign)->deliver($claimed);

        $this->assertSame(0, $sent);
        Notification::assertNothingSent();
        foreach ($recipients as $recipient) {
            $recipient->refresh();
            $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $recipient->status);
            $this->assertSame('cancelled', $recipient->reason);
        }
    }

    public function testARecipientAnotherWorkerTookOverIsNotSent(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('taken@example.com');
        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $recipient = $this->addRecipient($campaign, $lead);
        $claimed = CampaignClaims::claim($campaign, 1);
        CampaignRecipient::query()->whereKey($recipient->getId())->update(['claim_token' => 'another-worker']);

        $sent = new LeadPeopleCampaignDelivery($campaign)->deliver($claimed);

        $this->assertSame(0, $sent);
        Notification::assertNothingSent();
        $this->assertSame(CampaignRecipientStatusEnum::SENDING->value, $recipient->refresh()->status);
    }

    public function testACancelledCampaignSendsNothing(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->addEmail('cancelled-' . uniqid() . '@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $recipient = $this->addPeopleRecipient($campaign, $person);
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::CANCELLED->value]);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $recipient->refresh()->status);
        Notification::assertNothingSent();
    }

    public function testALeadEmailIsRenderedInTheCampaignsTemplate(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $templateName = 'tpl-' . uniqid();
        $created = new CreateTemplateTool()
            ->withContext(app(Apps::class), $company, auth()->user())
            ->__invoke(name: $templateName, html: '<p>{{ content }}</p>');
        $this->assertTrue($created['success']);

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('templated-' . uniqid() . '@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $campaign->template_name = $templateName;
        $campaign->saveOrFail();
        $this->addRecipient($campaign, $lead);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->getTemplateName() === $templateName,
        );
    }

    public function testAnImportantCampaignMarksItsLeadEmailsImportant(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('important-' . uniqid() . '@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $campaign->is_important = true;
        $campaign->saveOrFail();
        $this->addRecipient($campaign, $lead);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        Notification::assertSentOnDemand(
            Blank::class,
            fn (Blank $notification): bool => $notification->isImportant(),
        );
    }

    public function testALeadEmailTheLedgerFiledAsFailedIsAFailedRecipientNotASentOne(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $templateName = $this->makeUnrenderableTemplate($company)->name;

        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('unsent-' . uniqid() . '@example.com');

        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $campaign->template_name = $templateName;
        $campaign->saveOrFail();
        $recipient = $this->addRecipient($campaign, $lead);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $recipient->refresh()->status);
        $this->assertNull($recipient->sent_at);
        $campaign->refresh();
        $this->assertSame(0, $campaign->sent_count);
        $this->assertSame(1, $campaign->failed_count);
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->status);
        Notification::assertNothingSent();
    }

    public function testAJobForAFinishedCampaignDoesNothing(): void
    {
        Notification::fake();
        $company = Companies::factory()->create();
        $campaign = $this->campaignFor($company, 'email', 'Hello');
        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $recipient->saveOrFail();
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::SENT->value]);

        new ProcessCampaignJob(app(Apps::class), $campaign)->handle();

        $this->assertSame(CampaignStatusEnum::SENT->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::PENDING->value, $recipient->refresh()->status);
    }

    public function testAJobThatDiesBeforeRunningFilesTheCampaignFailedForARetry(): void
    {
        $campaign = $this->campaignFor(Companies::factory()->create(), 'email', 'Hello');
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::SCHEDULED->value]);
        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $recipient->saveOrFail();

        new ProcessCampaignJob(app(Apps::class), $campaign)->failed(new RuntimeException('expired'));

        $campaign->refresh();
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->status);
        $this->assertSame(1, $campaign->failed_count);
        $recipient->refresh();
        $this->assertSame(CampaignRecipientStatusEnum::FAILED->value, $recipient->status);
        $this->assertSame('job_failed', $recipient->reason);
    }

    public function testAFailedJobLeavesACancelledCampaignAsItIs(): void
    {
        $campaign = $this->campaignFor(Companies::factory()->create(), 'email', 'Hello');
        Campaign::query()->whereKey($campaign->getId())->update(['status' => CampaignStatusEnum::CANCELLED->value]);
        $recipient = CampaignRecipient::pending($campaign, leadId: null, peopleId: null);
        $recipient->status = CampaignRecipientStatusEnum::SKIPPED->value;
        $recipient->saveOrFail();

        new ProcessCampaignJob(app(Apps::class), $campaign)->failed(new RuntimeException('expired'));

        $this->assertSame(CampaignStatusEnum::CANCELLED->value, $campaign->refresh()->status);
        $this->assertSame(CampaignRecipientStatusEnum::SKIPPED->value, $recipient->refresh()->status);
    }
}
