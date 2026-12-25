<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\LeadRefTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class LeadRefToolLeadsAttemptsTest extends TestCase
{
    use DatabaseTransactions;

    private const string XML = '<adf><comments>Is it still available?</comments></adf>';

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
    }

    public function testAnAdfAttemptGivesItsParsedForm(): void
    {
        $lead = $this->createLead();
        $this->keepOriginal($lead, ['raw' => self::XML, 'parsed' => ['comments' => 'Is it still available?']]);

        $attempts = $this->refOf($lead)['leads_attempts'];

        $this->assertCount(1, $attempts);
        $this->assertSame('vinsolution', $attempts[0]['source']);
        $this->assertSame('adf', $attempts[0]['format']);
        $this->assertSame(['comments' => 'Is it still available?'], $attempts[0]['request']);
    }

    public function testAnAdfAttemptGivesTheXmlWhenNothingWasParsed(): void
    {
        $lead = $this->createLead();
        $this->keepOriginal($lead, ['raw' => self::XML, 'parsed' => []]);

        $this->assertSame(self::XML, $this->refOf($lead)['leads_attempts'][0]['request']);
    }

    public function testAJsonAttemptGivesWhatTheProviderSent(): void
    {
        $lead = $this->createLead();
        $this->keepOriginal(
            $lead,
            ['raw' => ['comments' => 'Is it still available?'], 'parsed' => null],
            LeadAttemptFormatEnum::JSON
        );

        $attempt = $this->refOf($lead)['leads_attempts'][0];

        $this->assertSame('json', $attempt['format']);
        $this->assertSame(['comments' => 'Is it still available?'], $attempt['request']);
    }

    public function testEveryAttemptIsListedOldestFirstWithoutTheReceiverKey(): void
    {
        $lead = $this->createLead();
        $this->keepReceiverAttempt($lead);
        $this->keepOriginal($lead, ['raw' => self::XML, 'parsed' => null]);

        $attempts = $this->refOf($lead)['leads_attempts'];

        $this->assertSame(['receiver', 'vinsolution'], array_column($attempts, 'source'));
        $this->assertNull($attempts[0]['format']);
        $this->assertSame(['message' => 'Call me'], $attempts[0]['request']);
    }

    public function testALeadWithoutAttemptsHasNoSuchKey(): void
    {
        $this->assertArrayNotHasKey('leads_attempts', $this->refOf($this->createLead()));
    }

    private function keepReceiverAttempt(Lead $lead): void
    {
        LeadAttempt::create([
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
            'leads_id' => $lead->getId(),
            'source' => 'receiver',
            'processed' => 1,
            'request' => ['message' => 'Call me', 'public_key' => 'receiver-key'],
            'header' => [],
        ]);
    }

    /**
     * @param array<string, mixed> $request
     */
    private function keepOriginal(
        Lead $lead,
        array $request,
        LeadAttemptFormatEnum $format = LeadAttemptFormatEnum::ADF
    ): void {
        LeadAttempt::create([
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
            'leads_id' => $lead->getId(),
            'source' => 'vinsolution',
            'format' => $format,
            'processed' => 1,
            'request' => $request,
            'header' => [],
        ]);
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
