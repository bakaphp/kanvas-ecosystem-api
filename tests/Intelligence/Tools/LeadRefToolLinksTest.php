<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\ShortIo\Enums\ConfigurationEnum as ShortIoConfigurationEnum;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\LeadRefTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

/**
 * Every test takes a fresh company: settings land in Redis and never roll back.
 */
final class LeadRefToolLinksTest extends TestCase
{
    use DatabaseTransactions;

    private const string TEMPLATE = 'https://apply.example.com?lead_uuid={lead_uuid}';

    protected $connectionsToTransact = [null, 'crm', 'social'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->company->setEncrypted(ShortIoConfigurationEnum::API_KEY->value, 'company-key');
        $this->company->set(ShortIoConfigurationEnum::DOMAIN->value, 'go.example.com');
    }

    public function testALeadGetsItsCompanyLinkFilledInAndShortened(): void
    {
        Http::fake(['api.short.io/links' => Http::response(['shortURL' => 'https://go.example.com/abc'])]);
        $this->company->set(ConfigurationEnum::LEAD_LINKS->value, ['application' => self::TEMPLATE]);
        $lead = $this->createLead();
        $longUrl = 'https://apply.example.com?lead_uuid=' . $lead->uuid;

        $result = $this->refOf($lead);

        $this->assertSame(['application' => 'https://go.example.com/abc'], $result['links']);
        Http::assertSent(fn (Request $request): bool => $request['originalURL'] === $longUrl
            && $request['domain'] === 'go.example.com'
            && $request->hasHeader('Authorization', 'company-key'));
    }

    public function testTheShortLinkOfALeadIsCreatedOnce(): void
    {
        Http::fake(['api.short.io/links' => Http::response(['shortURL' => 'https://go.example.com/abc'])]);
        $this->company->set(ConfigurationEnum::LEAD_LINKS->value, ['application' => self::TEMPLATE]);
        $lead = $this->createLead();

        $this->refOf($lead);
        $second = $this->refOf($lead);

        $this->assertSame('https://go.example.com/abc', $second['links']['application']);
        Http::assertSentCount(1);
    }

    public function testAShortIoFailureGivesTheFullLinkAndIsTriedAgain(): void
    {
        Http::fake(['api.short.io/links' => Http::sequence()
            ->push(['error' => 'down'], 503)
            ->push(['shortURL' => 'https://go.example.com/abc'])]);
        $this->company->set(ConfigurationEnum::LEAD_LINKS->value, ['application' => self::TEMPLATE]);
        $lead = $this->createLead();

        $this->assertSame(
            'https://apply.example.com?lead_uuid=' . $lead->uuid,
            $this->refOf($lead)['links']['application']
        );
        $this->assertSame('https://go.example.com/abc', $this->refOf($lead)['links']['application']);
    }

    public function testATemplateThatIsNotAnHttpsUrlIsLeftOut(): void
    {
        Http::fake(['api.short.io/links' => Http::response(['shortURL' => 'https://go.example.com/abc'])]);
        $this->company->set(ConfigurationEnum::LEAD_LINKS->value, [
            'insecure' => 'http://apply.example.com?lead_uuid={lead_uuid}',
            'script' => 'javascript:alert(1)',
            'not_text' => ['https://apply.example.com'],
            'portal' => 'https://portal.example.com/leads/{lead_id}',
        ]);
        $lead = $this->createLead();
        $portalUrl = 'https://portal.example.com/leads/' . $lead->getId();

        $this->assertSame(['portal' => 'https://go.example.com/abc'], $this->refOf($lead)['links']);
        Http::assertSent(fn (Request $request): bool => $request['originalURL'] === $portalUrl);
    }

    public function testACompanyWithoutLinksAddsNothingToTheReference(): void
    {
        Http::fake();

        $this->assertArrayNotHasKey('links', $this->refOf($this->createLead()));
        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function refOf(Lead $lead): array
    {
        /** @var Users $user */
        $user = auth()->user();

        return new LeadRefTool()
            ->withContext(app(Apps::class), $this->company, $user)
            ->__invoke(lead_id: $lead->getId());
    }

    private function createLead(): Lead
    {
        return Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company->getId())
            ->create();
    }
}
