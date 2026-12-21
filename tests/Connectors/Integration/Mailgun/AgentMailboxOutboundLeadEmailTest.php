<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Mailgun;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Enums\CustomFieldEnum;
use Kanvas\Connectors\Mailgun\Services\AgentMailboxService;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendEmailTool;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;
use Tests\Traits\MakesFilesystemRows;

/**
 * The outbound half of the agent mailbox: an agent that owns an address writes to the prospect from
 * it, instead of the company's SMTP identity. The reply lane already did this; these cover the sends
 * the agent starts — send_lead_email, follow-ups and first-touch outreach.
 */
final class AgentMailboxOutboundLeadEmailTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use MakesFilesystemRows;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social', 'intelligence'];

    private const string DOMAIN = 'agents.kanvas.test';

    private Apps $kanvasApp;
    private Companies $company;
    private Users $user;

    /**
     * Unique per test: this suite runs without DatabaseTransactions, and the send files a delivery
     * attempt under this id, so a fixed one would collide with the attempt an earlier run left behind.
     */
    private string $mailgunId;

    /**
     * Credentials go on `config`, not on the app or the company: LeadObserver creates a channel and
     * needs Bouncer roles, which only the seeded app has, so the lead cannot move to an app of its
     * own — and writing Mailgun settings onto the SHARED app/company would leak into every sibling
     * paratest process. `services.mailgun.*` is the documented last-resort fallback for both, and it
     * dies with the test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();
        $this->kanvasApp = app(Apps::class);

        config([
            'services.mailgun.secret' => 'key-test',
            'services.mailgun.domain' => self::DOMAIN,
        ]);

        $this->mailgunId = 'sent-' . Str::lower(Str::random(12)) . '@' . self::DOMAIN;
        Http::fake([
            'api.mailgun.net/v3/*/messages' => Http::response(['id' => '<' . $this->mailgunId . '>']),
            '*' => Http::response([]),
        ]);
    }

    /**
     * A sibling process may have set a real domain on the shared app/company, which outranks the
     * config fallback — so the URL assertion asks the service which domain actually won rather than
     * assuming ours did. The From address is unaffected: this test writes the mailbox itself.
     */
    private function sendingDomain(Agent $agent): string
    {
        return new AgentMailboxService()->domainFor($agent);
    }

    public function testAnAgentWithAMailboxSendsFromItsOwnAddress(): void
    {
        Notification::fake();
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        $result = new SendMessageToLeadAction($lead)->execute(
            channel: LeadCommunicationChannelEnum::EMAIL->value,
            message: 'Here is the quote you asked for.',
            title: 'Your quote',
            to: 'prospect@example.com',
            fromAgent: $agent,
        );

        $this->assertSame($this->addressOf($agent), $result['from']);
        $this->assertSame('agent-mailbox', $result['template']);

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/v3/' . $this->sendingDomain($agent) . '/messages')
            && str_contains((string) $request->body(), $this->addressOf($agent))
            && str_contains((string) $request->body(), 'prospect@example.com'));

        // The company SMTP identity is the thing being replaced, not doubled up on.
        Notification::assertNothingSent();
    }

    public function testTheSendIsFiledAsADeliveryForTheLeadsPerson(): void
    {
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        $result = new SendMessageToLeadAction($lead)->execute(
            channel: LeadCommunicationChannelEnum::EMAIL->value,
            message: 'Here is the quote.',
            title: 'Your quote',
            to: 'prospect@example.com',
            fromAgent: $agent,
        );

        // The id the delivery webhook matches on, without the angle brackets the send API wraps it in.
        $this->assertSame('mailgun', $result['provider']);
        $this->assertSame($this->mailgunId, $result['provider_message_id']);

        $delivery = Delivery::query()
            ->where('provider', 'mailgun')
            ->where('external_id', $result['provider_message_id'])
            ->firstOrFail();
        $this->assertSame('accepted', $delivery->status->value);
        $this->assertSame('prospect@example.com', $delivery->to_address);
        $this->assertSame($lead->people->getId(), (int) $delivery->request->people_id);
        $this->assertSame($result['attempt_uuid'], $delivery->uuid);
    }

    public function testTheAgentAddressIsAlsoTheReplyTo(): void
    {
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        new SendMessageToLeadAction($lead)->execute(
            channel: LeadCommunicationChannelEnum::EMAIL->value,
            message: 'Here is the quote.',
            title: 'Your quote',
            to: 'prospect@example.com',
            fromAgent: $agent,
        );

        // Without this the prospect's answer goes to the company inbox and the agent never sees it.
        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'h:Reply-To')
            && str_contains((string) $request->body(), $this->addressOf($agent)));
    }

    public function testCcSurvivesTheAgentLane(): void
    {
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        $result = new SendMessageToLeadAction($lead)->execute(
            channel: LeadCommunicationChannelEnum::EMAIL->value,
            message: 'Here is the quote.',
            title: 'Your quote',
            to: 'prospect@example.com',
            cc: ['spouse@example.com'],
            fromAgent: $agent,
        );

        $this->assertSame(['spouse@example.com'], $result['cc']);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'name="cc"')
            && str_contains((string) $request->body(), 'spouse@example.com'));
    }

    public function testTracksOpensAndStampsThePeopleIdForTheLeadBeingEmailed(): void
    {
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        new SendMessageToLeadAction($lead)->execute(
            channel: LeadCommunicationChannelEnum::EMAIL->value,
            message: 'Here is the quote.',
            title: 'Your quote',
            to: 'prospect@example.com',
            fromAgent: $agent,
        );

        $peopleId = (string) $lead->people->getId();

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'name="o:tracking-opens"')
            && str_contains((string) $request->body(), 'name="v:people_id"')
            && str_contains((string) $request->body(), $peopleId));
    }

    public function testACampaignSendStampsTheCampaignRecipientIdSoTheOpenFindsItsSlot(): void
    {
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        $campaign = new Campaign();
        $campaign->apps_id = $this->kanvasApp->getId();
        $campaign->companies_id = $lead->companies_id;
        $campaign->users_id = $this->user->getId();
        $campaign->channel = LeadCommunicationChannelEnum::EMAIL->value;
        $campaign->message = 'Batch body';
        $campaign->status = CampaignStatusEnum::SENDING->value;
        $campaign->saveOrFail();
        $recipient = CampaignRecipient::pending($campaign, $lead->getId(), (int) $lead->people_id);
        $recipient->saveOrFail();

        new SendMessageToLeadAction($lead)
            ->forCampaignRecipient($recipient)
            ->execute(
                channel: LeadCommunicationChannelEnum::EMAIL->value,
                message: 'Batch body',
                title: 'Batch',
                to: 'prospect@example.com',
                fromAgent: $agent,
            );

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'name="v:campaign_recipient_id"')
            && str_contains((string) $request->body(), (string) $recipient->getId()));
    }

    public function testAnAgentWithoutAMailboxStillSendsOnTheCompanyIdentity(): void
    {
        Notification::fake();
        $agent = $this->agent();
        $lead = $this->leadWithEmail('prospect@example.com');

        $result = new SendMessageToLeadAction($lead)->execute(
            channel: LeadCommunicationChannelEnum::EMAIL->value,
            message: 'Here is the quote.',
            title: 'Your quote',
            to: 'prospect@example.com',
            fromAgent: $agent,
        );

        $this->assertSame('first-time-agent-engagement', $result['template']);
        Notification::assertSentOnDemand(Blank::class);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/messages'));
    }

    public function testSendEmailToolUsesTheActingAgentsMailbox(): void
    {
        Notification::fake();
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');

        $result = new SendEmailTool()
            ->withContext($this->kanvasApp, $this->company, $this->user, $agent)
            ->__invoke(
                lead_id: $lead->getId(),
                subject: 'Your quote',
                body: 'Here is the quote you asked for.',
            );

        $this->assertSame('success', $result['status']);
        $this->assertSame($this->addressOf($agent), $result['from']);
        Notification::assertNothingSent();
    }

    /**
     * A stored file's URL ends in a generated name, so the attachment is named after the file itself.
     */
    public function testSendEmailToolAttachesAFileUnderItsOwnName(): void
    {
        Notification::fake();
        SafeUrlFetcher::fake(fn (string $url): string => '%PDF-1.4 the tender terms');
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');
        $file = $this->makeFilesystemRowForCurrentCompany('terms.pdf');
        $file->url = 'https://cdn.example.test/' . uniqid() . '.pdf';
        $file->saveOrFail();

        $result = new SendEmailTool()
            ->withContext(
                $this->kanvasApp,
                $this->company,
                $this->user,
                $agent
            )
            ->__invoke(
                lead_id: $lead->getId(),
                subject: 'The tender terms',
                body: 'The terms are attached.',
                attachment_filesystem_ids: [$file->getId()],
            );

        $this->assertSame('success', $result['status'], json_encode($result));
        $this->assertSame(1, $result['attachments_count']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/messages')
            && str_contains((string) $request->body(), 'filename="terms.pdf"')
            && str_contains((string) $request->body(), '%PDF-1.4 the tender terms'));
    }

    /**
     * A failed delivery is a result, not a throw: read as a send, the agent tells the person the
     * email is on its way and the lead gets a note for mail that never left.
     */
    public function testAnEmailWhoseFileCannotBeReadIsNotReportedAsSent(): void
    {
        Notification::fake();
        SafeUrlFetcher::fake(fn (string $url): string => throw new RuntimeException('The file is gone'));
        $agent = $this->agentWithMailbox();
        $lead = $this->leadWithEmail('prospect@example.com');
        $file = $this->makeFilesystemRowForCurrentCompany('terms.pdf');

        $result = new SendEmailTool()
            ->withContext(
                $this->kanvasApp,
                $this->company,
                $this->user,
                $agent
            )
            ->__invoke(
                lead_id: $lead->getId(),
                subject: 'The tender terms',
                body: 'The terms are attached.',
                attachment_filesystem_ids: [$file->getId()],
            );

        $this->assertSame('error', $result['status'], json_encode($result));
        $this->assertStringContainsString('NOT sent', $result['message']);
        $this->assertArrayNotHasKey('message_id', $result);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/messages'));
    }

    private function leadWithEmail(string $email): Lead
    {
        $lead = Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();

        $lead->people->contacts()
            ->whereIn('contacts_types_id', [
                ContactTypeEnum::PRIMARY_EMAIL->value,
                ContactTypeEnum::EMAIL->value,
                ContactTypeEnum::SECONDARY_EMAIL->value,
            ])
            ->delete();
        $lead->people->addEmail($email);

        return $lead;
    }

    private function agentWithMailbox(): Agent
    {
        $agent = $this->agent();
        $agent->set(CustomFieldEnum::MAILBOX_ADDRESS->value, $this->addressOf($agent));

        // What setup makes of a mailbox: a connection of its own, owned by the agent.
        $this->connection('mailgun', $this->addressOf($agent), [
            'config' => [
                'domain' => $this->sendingDomain($agent),
                'agent_id' => $agent->getId(),
                Connection::PERSONAL => true,
            ],
        ]);

        return $agent;
    }

    /**
     * Names are randomized for the same reason the provisioning suite randomizes them: this runs
     * without DatabaseTransactions, so a fixed name lets an earlier run own the address.
     */
    private function agent(): Agent
    {
        return Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'name' => 'Sofia' . Str::random(8),
                'user_id' => $this->user->getId(),
            ]);
    }

    private function addressOf(Agent $agent): string
    {
        return Str::slug($agent->name) . '@' . self::DOMAIN;
    }
}
