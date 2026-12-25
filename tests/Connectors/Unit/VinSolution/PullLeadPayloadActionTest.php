<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Connectors\VinSolution\Actions\PullLeadPayloadAction;
use Kanvas\Connectors\VinSolution\Leads\LeadPayloadClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Mockery;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\TestCase;

final class PullLeadPayloadActionTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;

    private const ADF = '<?xml version="1.0"?><?adf version="1.0"?>'
        . '<adf><prospect><vehicle><make>Example</make></vehicle></prospect></adf>';

    protected $connectionsToTransact = [null, 'crm'];

    public function testStoresTheLeadAsItsProviderSentItOnce(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $attempt = new PullLeadPayloadAction(
            $lead,
            $this->clientReturning($this->payload()),
            $this->vinSolutionSessionReturning()
        )->execute();

        $this->assertInstanceOf(LeadAttempt::class, $attempt);
        $stored = $attempt->fresh();
        $this->assertSame(LeadAttemptFormatEnum::ADF, $stored->format);
        $this->assertSame(PullLeadPayloadAction::SOURCE, $stored->source);
        $this->assertSame($lead->getId(), (int) $stored->leads_id);
        $this->assertSame(self::ADF, $stored->request['raw']);
        $this->assertSame(700200300, $stored->request['external_id']);
        $this->assertSame('Example Leads', $stored->request['parsed']['LeadProvider']['Name']);
        $this->assertSame('X-Example: 1', $stored->header['source_metadata']);

        $client = Mockery::mock(LeadPayloadClient::class);
        $client->shouldNotReceive('getPayload');

        $this->assertNull(new PullLeadPayloadAction($lead, $client, $this->vinSolutionSessionReturning())->execute());
        $this->assertSame(1, $this->adfAttempts($lead));
    }

    public function testASoftDeletedOriginalStillCountsAsStored(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        LeadAttempt::create([
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
            'leads_id' => $lead->getId(),
            'source' => PullLeadPayloadAction::SOURCE,
            'format' => LeadAttemptFormatEnum::ADF,
            'processed' => 1,
            'is_deleted' => 1,
        ]);

        $this->assertMakesNoCall($lead);
    }

    public function testAnotherPullStoringItFirstIsNotAnError(): void
    {
        $lead = $this->makeVinSolutionMappedLead();

        $client = Mockery::mock(LeadPayloadClient::class);
        $client->shouldReceive('getPayload')->andReturnUsing(function () use ($lead): array {
            LeadAttempt::create([
                'companies_id' => $lead->companies_id,
                'apps_id' => $lead->apps_id,
                'leads_id' => $lead->getId(),
                'source' => PullLeadPayloadAction::SOURCE,
                'format' => LeadAttemptFormatEnum::ADF,
                'processed' => 1,
            ]);

            return $this->payload();
        });

        $this->assertNull(new PullLeadPayloadAction($lead, $client, $this->vinSolutionSessionReturning())->execute());
        $this->assertSame(1, $this->adfAttempts($lead));
    }

    public function testALeadSentAsJsonIsStoredAsJson(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $session = $this->vinSolutionSessionReturning();
        $payload = $this->jsonPayload(['LeadProvider' => ['Name' => 'Example Json Leads']]);

        $attempt = new PullLeadPayloadAction($lead, $this->clientReturning($payload), $session)->execute();

        $stored = $attempt?->fresh();
        $this->assertSame(LeadAttemptFormatEnum::JSON, $stored?->format);
        $this->assertSame('Json', $stored->request['kind']);
        $this->assertSame('Example Json Leads', $stored->request['raw']['LeadProvider']['Name']);
        $this->assertNull($stored->request['parsed']);

        $this->assertNull($lead->originalAdf(), 'the lead intent agent reads the ADF only');
        $this->assertMakesNoCall($lead);
    }

    public function testJsonSentAsTextIsStoredDecoded(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $payload = $this->jsonPayload('{"LeadProvider":{"Name":"Example Json Leads"}}');

        $attempt = new PullLeadPayloadAction(
            $lead,
            $this->clientReturning($payload),
            $this->vinSolutionSessionReturning()
        )->execute();

        $this->assertSame('Example Json Leads', $attempt?->request['raw']['LeadProvider']['Name']);
    }

    public function testALeadWithOnlyTheParsedJsonIsStoredAsJson(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $payload = $this->payload();
        $payload['primary']['xml'] = null;
        $session = $this->vinSolutionSessionReturning();

        $attempt = new PullLeadPayloadAction($lead, $this->clientReturning($payload), $session)->execute();

        $this->assertSame(LeadAttemptFormatEnum::JSON, $attempt?->format);
        $this->assertNull($attempt->request['raw']);
        $this->assertSame('Example Leads', $attempt->request['parsed']['LeadProvider']['Name']);
    }

    public function testAPayloadWithNeitherAdfNorJsonStoresNothing(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $payload = $this->payload();
        $payload['primary']['xml'] = null;
        $payload['additional']['json'] = null;

        $session = $this->vinSolutionSessionReturning();

        $this->assertNull(new PullLeadPayloadAction($lead, $this->clientReturning($payload), $session)->execute());
        $this->assertNull(new PullLeadPayloadAction($lead, $this->clientReturning(null), $session)->execute());
        $this->assertSame(0, $lead->attempts()->count());
    }

    public function testACompanyWithNoSessionMakesNoCall(): void
    {
        $this->assertMakesNoCall($this->makeVinSolutionMappedLead(withSession: false));
    }

    public function testALeadNotLinkedToVinSolutionsMakesNoCall(): void
    {
        $this->assertMakesNoCall($this->makeVinSolutionMappedLead(vinLeadId: null));
    }

    public function testASignedOutSessionStoresNothing(): void
    {
        $lead = $this->makeVinSolutionMappedLead();
        $session = Mockery::mock(SessionTokenService::class);
        $session->shouldReceive('withAccessToken')
            ->andThrow(new ValidationException('VinSolutions session is not authenticated'));

        $client = Mockery::mock(LeadPayloadClient::class);

        $this->assertNull(new PullLeadPayloadAction($lead, $client, $session)->execute());
        $this->assertSame(0, $this->adfAttempts($lead));
    }

    private function assertMakesNoCall(Lead $lead): void
    {
        $client = Mockery::mock(LeadPayloadClient::class);
        $client->shouldNotReceive('getPayload');

        $this->assertNull(new PullLeadPayloadAction($lead, $client, $this->vinSolutionSessionReturning())->execute());
    }

    private function clientReturning(?array $payload): LeadPayloadClient
    {
        $client = Mockery::mock(LeadPayloadClient::class);
        $client->shouldReceive('getPayload')->with('token-xyz', 700200300)->andReturn($payload);

        return $client;
    }

    private function adfAttempts(Lead $lead): int
    {
        return $lead->attempts()->where('format', LeadAttemptFormatEnum::ADF->value)->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonPayload(array|string $json): array
    {
        return [
            ...$this->payload(),
            'kind' => 'Json',
            'primary' => [
                'contentType' => 'application/json',
                'xml' => null,
                'json' => $json,
            ],
            'additional' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'autoLeadId' => 700200300,
            'autoLeadMessageId' => 900100200,
            'kind' => 'XmlProcessedThroughLeadZilla',
            'createdUtc' => '2026-12-16T23:25:27Z',
            'primary' => [
                'contentType' => 'text/xml',
                'xml' => self::ADF,
                'sourceMetaData' => 'X-Example: 1',
            ],
            'additional' => [
                'contentType' => 'application/json',
                'json' => ['LeadProvider' => ['Name' => 'Example Leads']],
            ],
        ];
    }
}
