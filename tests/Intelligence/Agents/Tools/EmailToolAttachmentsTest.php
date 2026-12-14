<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendEmailTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendPersonEmailTool;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\MakesAgents;
use Tests\Traits\MakesFilesystemRows;

/**
 * An email tool carries a file only when the model names it by id. Any file of the company resolves
 * by id, so the lead tool attaches for an agent known to talk to staff and for no other.
 */
final class EmailToolAttachmentsTest extends TestCase
{
    use MakesAgents;
    use MakesFilesystemRows;

    private Apps $kanvasApp;
    private Companies $company;
    private Users $user;

    protected function setUp(): void
    {
        parent::setUp();

        // CI's SMTP host may be Mailgun's, which files a delivery; that lane has its own suite.
        config(['mail.mailers.smtp.host' => 'smtp.example.com']);
        Notification::fake();

        $this->kanvasApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();
    }

    public function testAnInternalAgentAttachesTheNamedFilesToALeadEmail(): void
    {
        $lead = $this->lead();
        $terms = $this->makeFilesystemRowForCurrentCompany('terms.pdf');
        $matrix = $this->makeFilesystemRowForCurrentCompany('matrix.pdf');

        $result = $this->leadTool($this->makeSigningAgent($this->company, signs: false))->__invoke(
            lead_id: $lead->getId(),
            subject: 'The tender documents',
            body: 'Both documents are attached.',
            attachment_filesystem_ids: [$terms->getId(), $matrix->getId()],
        );

        $this->assertSame('success', $result['status'], json_encode($result));
        $this->assertSame(2, $result['attachments_count']);
        $this->assertSame(['terms.pdf', 'matrix.pdf'], array_column($result['attachments'], 'file_name'));
        $this->assertSame([$terms->url, $matrix->url], $this->sentEmail()->pathAttachment);

        $outbound = Message::getById($result['message_id'], $this->kanvasApp);
        $this->assertEqualsCanonicalizing(
            [$terms->url, $matrix->url],
            $outbound->getFiles()->pluck('url')->all(),
            'The message that records the email shows the files it carried'
        );
    }

    public function testACustomerFacingAgentIsNeverOfferedOrAllowedAttachments(): void
    {
        $lead = $this->lead();
        $file = $this->makeFilesystemRowForCurrentCompany('another-prospects-quote.pdf');
        $tool = $this->leadTool($this->customerFacingAgent());

        $this->assertArrayNotHasKey('attachment_filesystem_ids', $this->propertyNames($tool));

        $result = $tool->__invoke(
            lead_id: $lead->getId(),
            subject: 'Your quote',
            body: 'Here it is.',
            attachment_filesystem_ids: [$file->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Nothing was sent', $result['message']);
        Notification::assertNothingSent();
    }

    public function testAToolWithNoKnownAgentDoesNotAttach(): void
    {
        $lead = $this->lead();
        $file = $this->makeFilesystemRowForCurrentCompany('terms.pdf');

        $result = $this->leadTool(null)->__invoke(
            lead_id: $lead->getId(),
            subject: 'Your quote',
            body: 'Here it is.',
            attachment_filesystem_ids: [$file->getId()],
        );

        $this->assertSame('error', $result['status']);
        Notification::assertNothingSent();
    }

    public function testAFileOfAnotherCompanyRefusesTheWholeLeadEmail(): void
    {
        $lead = $this->lead();
        $own = $this->makeFilesystemRowForCurrentCompany('terms.pdf');
        $foreign = $this->makeFilesystemRow(Companies::factory()->create()->getId(), 'payroll.pdf');
        $tool = $this->leadTool($this->makeSigningAgent($this->company, signs: false));

        $this->assertArrayHasKey('attachment_filesystem_ids', $this->propertyNames($tool));

        $result = $tool->__invoke(
            lead_id: $lead->getId(),
            subject: 'The tender documents',
            body: 'Both documents are attached.',
            attachment_filesystem_ids: [$own->getId(), $foreign->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString((string) $foreign->getId(), $result['message']);
        $this->assertStringNotContainsString('payroll.pdf', $result['message']);
        Notification::assertNothingSent();
    }

    public function testFilesTooLargeTogetherRefuseTheWholeLeadEmail(): void
    {
        $lead = $this->lead();
        $file = $this->makeFilesystemRowForCurrentCompany('walkthrough.pdf');
        $file->size = (string) (19 * 1024 * 1024);
        $file->saveOrFail();

        $result = $this->leadTool($this->makeSigningAgent($this->company, signs: false))->__invoke(
            lead_id: $lead->getId(),
            subject: 'The walkthrough',
            body: 'It is attached.',
            attachment_filesystem_ids: [$file->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('18 MB', $result['message']);
        Notification::assertNothingSent();
    }

    public function testAPersonEmailCarriesTheNamedFile(): void
    {
        $person = $this->person();
        $file = $this->makeFilesystemRowForCurrentCompany('brochure.pdf');

        $result = new SendPersonEmailTool()
            ->withContext($this->kanvasApp, $this->company, $this->user)
            ->__invoke(
                person_id: $person->getId(),
                subject: 'The brochure',
                body: 'It is attached.',
                attachment_filesystem_ids: [$file->getId()],
            );

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame(['brochure.pdf'], array_column($result['attachments'], 'file_name'));
        $this->assertSame([$file->url], $this->sentEmail()->pathAttachment);
    }

    public function testAnUnknownFileRefusesThePersonEmail(): void
    {
        $person = $this->person();

        $result = new SendPersonEmailTool()
            ->withContext($this->kanvasApp, $this->company, $this->user)
            ->__invoke(
                person_id: $person->getId(),
                subject: 'The brochure',
                body: 'It is attached.',
                attachment_filesystem_ids: [PHP_INT_MAX],
            );

        $this->assertFalse($result['success']);
        Notification::assertNothingSent();
    }

    private function lead(): Lead
    {
        $lead = Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $lead->people->contacts()->delete();
        $lead->people->addEmail('prospect-' . $lead->getId() . '@example.com');

        return $lead;
    }

    private function person(): People
    {
        $person = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $person->contacts()->delete();
        $person->addEmail('contact-' . $person->getId() . '@example.com');

        return $person;
    }

    private function leadTool(?Agent $agent): SendEmailTool
    {
        return new SendEmailTool()->withContext(
            $this->kanvasApp,
            $this->company,
            $this->user,
            $agent
        );
    }

    private function customerFacingAgent(): Agent
    {
        $type = AgentType::factory()
            ->withAppId($this->kanvasApp->getId())
            ->create(['provider' => 'neuron', 'handler' => SalesAgent::class]);

        return Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['agent_type_id' => $type->getId()]);
    }

    /**
     * @return array<string, true>
     */
    private function propertyNames(SendEmailTool $tool): array
    {
        $names = [];

        foreach ($tool->getProperties() as $property) {
            $names[$property->getName()] = true;
        }

        return $names;
    }

    private function sentEmail(): Blank
    {
        $sent = Notification::sent(new AnonymousNotifiable(), Blank::class);
        $this->assertCount(1, $sent);

        return $sent->first();
    }
}
