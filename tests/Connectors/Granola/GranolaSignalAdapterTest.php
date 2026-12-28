<?php

declare(strict_types=1);

namespace Tests\Connectors\Granola;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Granola\Enums\ConfigurationEnum;
use Kanvas\Connectors\Granola\GranolaSignalAdapter;
use Kanvas\Connectors\ReadAi\Enums\ConfigurationEnum as ReadAiConfigurationEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

class GranolaSignalAdapterTest extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'workflow'];

    private const string NOTE_ID = 'not_1d3tmYTlCICgjy';

    private const string NOTE_URL = 'public-api.granola.ai/v1/notes/' . self::NOTE_ID . '*';

    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    private const string SUMMARY = "### Renewal\n- Two years";

    private const string FORGED_SECRET = 'whsec_Zm9yZ2VkLXNlY3JldA==';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-19 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function connectedCompany(): Companies
    {
        $company = $this->freshCompany();
        $company->setEncrypted(ConfigurationEnum::API_KEY->value, 'grn_test_key');
        $company->setEncrypted(ConfigurationEnum::SIGNING_SECRET->value, self::SECRET);

        return $company;
    }

    private function body(string $eventType = 'note.generated'): string
    {
        return (string) json_encode($this->delivery($eventType));
    }

    /**
     * @return array<string, string>
     */
    private function delivery(string $eventType = 'note.generated'): array
    {
        return [
            'event_id' => 'evt_123',
            'event_type' => $eventType,
            'note_id' => self::NOTE_ID,
            'occurred_at' => '2026-12-19T11:58:00Z',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $body, string $secret = self::SECRET, ?int $timestamp = null): array
    {
        $timestamp ??= Carbon::now()->getTimestamp();
        $key = base64_decode(substr($secret, strlen('whsec_')), true);
        $signature = base64_encode(hash_hmac('sha256', "evt_123.{$timestamp}.{$body}", $key, true));

        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => 'evt_123',
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . $signature,
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $body, array $headers = ['CONTENT_TYPE' => 'application/json']): Request
    {
        return Request::create('https://localhost/v1/receiver/x', 'POST', [], [], [], $headers, $body);
    }

    private function signed(string $body, string $secret = self::SECRET, ?int $timestamp = null): Request
    {
        return $this->request($body, $this->headers($body, $secret, $timestamp));
    }

    /**
     * @param array<string, string> $speaker
     *
     * @return array<string, mixed>
     */
    private function entry(array $speaker, string $text, int $second): array
    {
        return [
            'speaker' => $speaker,
            'text' => $text,
            'start_time' => sprintf('2026-12-19T10:31:%02dZ', $second),
            'end_time' => sprintf('2026-12-19T10:31:%02dZ', $second + 1),
        ];
    }

    /**
     * Shaped like the Get Note example in Granola's API reference; names and companies are made up.
     *
     * @return array<string, mixed>
     */
    private function note(?array $transcript = null): array
    {
        return [
            'id' => self::NOTE_ID,
            'object' => 'note',
            'title' => 'Northwind renewal',
            'owner' => ['name' => 'Dana Ortiz', 'email' => 'dana@ourco.io'],
            'created_at' => '2026-12-19T11:00:00Z',
            'updated_at' => '2026-12-19T11:50:00Z',
            'deleted_at' => null,
            'web_url' => 'https://notes.granola.ai/d/f3e45e0f',
            'calendar_event' => [
                'event_title' => 'Northwind / OurCo',
                'invitees' => [['email' => 'lee@northwind.test'], ['email' => 'dana@ourco.io']],
                'organiser' => 'dana@ourco.io',
                'calendar_event_id' => 'cal_1',
                'scheduled_start_time' => '2026-12-19T10:30:00Z',
                'scheduled_end_time' => '2026-12-19T11:00:00Z',
            ],
            'attachments' => [],
            'attendees' => [
                ['name' => 'Dana Ortiz', 'email' => 'DANA@ourco.io'],
                ['name' => 'Sam Reyes', 'email' => 'sam@northwind.test'],
            ],
            'folder_membership' => [],
            'summary_text' => 'Northwind renews for two years.',
            'summary_markdown' => self::SUMMARY,
            'private_notes_text' => null,
            'private_notes_markdown' => null,
            'transcript' => $transcript ?? [
                $this->entry(['source' => 'microphone', 'attribution' => 'me'], 'Thanks for joining.', 0),
                $this->entry(['source' => 'speaker', 'name' => 'Sam Reyes'], 'We want two years.', 3),
                $this->entry(['source' => 'speaker', 'name' => 'Sam Reyes'], 'Same price.', 6),
                $this->entry(['source' => 'speaker', 'diarization_label' => 'Speaker B'], 'Agreed.', 8),
            ],
        ];
    }

    public function testAValidSignaturePasses(): void
    {
        $body = $this->body();

        $this->assertTrue(new GranolaSignalAdapter()->authenticate($this->signed($body), $this->connectedCompany()));
    }

    public function testAnyOfSeveralSignaturesMayMatch(): void
    {
        $body = $this->body();
        $headers = $this->headers($body);
        $headers['HTTP_WEBHOOK_SIGNATURE'] = 'v1,bm90LXRoaXMtb25l ' . $headers['HTTP_WEBHOOK_SIGNATURE'];

        $request = $this->request($body, $headers);

        $this->assertTrue(new GranolaSignalAdapter()->authenticate($request, $this->connectedCompany()));
    }

    public function testAForgedStaleOrUnconnectedRequestIsRefused(): void
    {
        $company = $this->connectedCompany();
        $body = $this->body();
        $adapter = new GranolaSignalAdapter();
        $stale = Carbon::now()->getTimestamp() - 301;

        $this->assertFalse($adapter->authenticate($this->request($body . ' ', $this->headers($body)), $company));
        $this->assertFalse($adapter->authenticate($this->signed($body, self::FORGED_SECRET), $company));
        $this->assertFalse($adapter->authenticate($this->signed($body, timestamp: $stale), $company));
        $this->assertFalse($adapter->authenticate($this->request($body), $company));
        $this->assertFalse($adapter->authenticate($this->signed($body), $this->freshCompany()));
        $this->assertFalse($adapter->isSigned($this->freshCompany()));
        $this->assertTrue($adapter->isSigned($company));
    }

    public function testTheNoteIsFetchedAndMapped(): void
    {
        Http::fake([self::NOTE_URL => Http::response($this->note())]);

        $signal = new GranolaSignalAdapter()->parse($this->delivery(), $this->connectedCompany());

        $this->assertSame(SignalSourceEnum::GRANOLA, $signal->source);
        $this->assertSame(self::NOTE_ID, $signal->externalId);
        $this->assertSame('Northwind renewal', $signal->title);
        $this->assertSame('2026-12-19T10:30:00Z', $signal->occurredAt);
        $this->assertSame(
            "Dana Ortiz: Thanks for joining.\nSam Reyes: We want two years. Same price.\nSpeaker B: Agreed.",
            $signal->content
        );
        $this->assertSame(['dana@ourco.io', 'sam@northwind.test', 'lee@northwind.test'], $signal->actorEmails());
        $this->assertSame(self::SUMMARY, $signal->metadata['summary']);
        $this->assertSame('https://notes.granola.ai/d/f3e45e0f', $signal->metadata['report_url']);

        Http::assertSent(
            static fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer grn_test_key')
                && str_contains($request->url(), 'include=transcript')
        );
    }

    public function testATranscriptTooLargeFallsBackToTheSummary(): void
    {
        Http::fake([
            self::NOTE_URL => Http::sequence()
                ->push(['code' => 'TRANSCRIPT_TOO_LARGE'], 413)
                ->push($this->note(transcript: [])),
        ]);

        $signal = new GranolaSignalAdapter()->parse($this->delivery(), $this->connectedCompany());

        $this->assertSame(self::SUMMARY, $signal->content);
        Http::assertSentCount(2);
    }

    public function testANoteGranolaCannotReturnCarriesNoContent(): void
    {
        Http::fake([self::NOTE_URL => Http::response(['code' => 'NOTE_NOT_FOUND'], 404)]);

        $signal = new GranolaSignalAdapter()->parse($this->delivery(), $this->connectedCompany());

        $this->assertSame('', $signal->content);
    }

    public function testAnEditIsNotRoutedAndNothingIsFetched(): void
    {
        Http::fake();

        $company = $this->connectedCompany();
        $edited = $this->delivery('note.edited');

        $this->assertSame('', new GranolaSignalAdapter()->parse($edited, $company)->content);
        $this->assertNull(SignalSourceEnum::parseWithFallback($edited, SignalSourceEnum::READ_AI, $company));
        Http::assertNothingSent();
    }

    public function testOtherSourcesPayloadsNeverCallGranola(): void
    {
        Http::fake();

        $payload = ['type' => 'transcript', 'transcript' => "Standup\nFri\n\n0:05 - Alex\nShipping today.\n"];
        $signal = SignalSourceEnum::parseWithFallback($payload, SignalSourceEnum::READ_AI, $this->connectedCompany());

        $this->assertSame(SignalSourceEnum::PLAIN_TRANSCRIPT, $signal?->source);
        Http::assertNothingSent();
    }

    public function testOnlyARequestAuthenticatedAsGranolaFetchesTheNote(): void
    {
        Http::fake([self::NOTE_URL => Http::response($this->note())]);

        $company = $this->connectedCompany();
        $signed = SignalSourceEnum::parseWithFallback($this->delivery(), SignalSourceEnum::GRANOLA, $company);
        $unsigned = SignalSourceEnum::parseWithFallback($this->delivery(), SignalSourceEnum::READ_AI, $company);

        $this->assertSame(SignalSourceEnum::GRANOLA, $signed?->source);
        $this->assertNull($unsigned);
        Http::assertSentCount(1);
    }

    /**
     * A receiver with no Read.ai key accepts unsigned requests; one shaped like a Granola delivery must
     * not make the orchestrator read the company's note with its key.
     */
    public function testAnUnsignedGranolaPayloadOnAReadAiReceiverIsIgnored(): void
    {
        Http::fake();

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $this->connectedCompany(),
            $this->testUser(),
            ['signal_source' => 'read_ai']
        );

        $result = new ProcessOrchestratorSignalJob($this->callFor($receiver, $this->delivery()))->execute();

        $this->assertSame('ignored', $result['status']);
        Http::assertNothingSent();
    }

    public function testOnlyGranolaClaimsARequestByItsHeaders(): void
    {
        $body = $this->body();
        $granola = $this->signed($body)->headers;

        $readAi = SignalSourceEnum::READ_AI;

        $this->assertSame(SignalSourceEnum::GRANOLA, SignalSourceEnum::forHeaders($granola, $readAi));
        $this->assertSame($readAi, SignalSourceEnum::forHeaders($this->request($body)->headers, $readAi));

        foreach (SignalSourceEnum::cases() as $source) {
            $expected = $source === SignalSourceEnum::GRANOLA;

            $this->assertSame($expected, $source->adapter()->claims($granola), $source->value);
        }
    }

    /**
     * One receiver per company: with Read.ai's key on it too, a Granola delivery must be checked
     * against Granola's secret, and a Read.ai one against Read.ai's.
     */
    public function testTheReceiverChecksEachSourceAgainstItsOwnKey(): void
    {
        Queue::fake();

        $company = $this->connectedCompany();
        $company->setEncrypted(ReadAiConfigurationEnum::SIGNING_KEY->value, base64_encode('read-ai-key'));
        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            ['signal_source' => 'read_ai']
        );
        $uri = '/v1/receiver/' . $receiver->uuid;
        $body = $this->body();
        $forgedReadAi = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_READ_SIGNATURE' => 'forged'];

        $this->call('POST', $uri, [], [], [], $this->headers($body), $body)->assertSuccessful();
        $this->call('POST', $uri, [], [], [], $this->headers($body, self::FORGED_SECRET), $body)->assertStatus(401);
        $this->call('POST', $uri, [], [], [], $forgedReadAi, '{}')->assertStatus(401);

        Queue::assertPushed(ProcessOrchestratorSignalJob::class, 1);
    }
}
