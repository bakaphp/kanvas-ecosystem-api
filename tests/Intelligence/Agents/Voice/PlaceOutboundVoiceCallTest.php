<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Voice;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Actions\Voice\PlaceOutboundVoiceCallAction;
use Kanvas\Intelligence\Agents\Exceptions\VoiceRuntimeUnreachableException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Tests\TestCase;

class PlaceOutboundVoiceCallTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'intelligence'];

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'kanvas.voice_runtime.url' => 'https://voice.test',
            'kanvas.voice_runtime.api_token' => 'runtime-token',
        ]);
        $company = Companies::getById(auth()->user()->getCurrentCompany()->getId());
        $this->agent = Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create(['voice_config' => ['phone_number' => '+15312334854']]);
    }

    public function testItSendsTheContextKeyAndStatusUrl(): void
    {
        Http::fake(['*/outbound' => Http::response(['call_id' => 'call_1', 'status' => 'queued'], 202)]);

        $call = new PlaceOutboundVoiceCallAction(
            $this->agent,
            '+18095550100',
            ['people_id' => '42', 'call_brief' => 'Follow up on the quote.'],
            'call:42:2026-12-07',
            'https://kanvas.test/voice/calls/status/abc',
        )->execute();

        $this->assertSame('call_1', $call['call_id']);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://voice.test/outbound'
                && $request->hasHeader('Authorization', 'Bearer runtime-token')
                && $request['to'] === '+18095550100'
                && $request['tenant_id'] === $this->agent->company->uuid
                && $request['run_spec'] === [
                    'agent_id' => $this->agent->uuid,
                    'context' => ['people_id' => '42', 'call_brief' => 'Follow up on the quote.'],
                ]
                && $request['idempotency_key'] === 'call:42:2026-12-07'
                && $request['callbacks'] === ['status_url' => 'https://kanvas.test/voice/calls/status/abc'];
        });
    }

    public function testAPlainCallSendsOnlyTheAgent(): void
    {
        Http::fake(['*/outbound' => Http::response(['call_id' => 'call_2'], 202)]);

        new PlaceOutboundVoiceCallAction($this->agent, '+18095550100')->execute();

        Http::assertSent(function (Request $request): bool {
            return $request['run_spec'] === ['agent_id' => $this->agent->uuid]
                && ! isset($request['idempotency_key'])
                && ! isset($request['callbacks']);
        });
    }

    public function testANumberOutsideE164IsRefusedBeforeCalling(): void
    {
        Http::fake();

        try {
            new PlaceOutboundVoiceCallAction($this->agent, '809-555-0100')->execute();
            $this->fail('Expected a non-E.164 number to be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('E.164', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function testARuntimeThatDoesntAnswerIsToldApartFromARefusal(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->expectException(VoiceRuntimeUnreachableException::class);

        new PlaceOutboundVoiceCallAction($this->agent, '+18095550100')->execute();
    }

    public function testARepeatRefusedByTheRuntimeSaysWhy(): void
    {
        Http::fake(['*/outbound' => Http::response(['detail' => 'duplicate idempotency_key'], 409)]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('HTTP 409');

        new PlaceOutboundVoiceCallAction($this->agent, '+18095550100', idempotencyKey: 'call:42:2026-12-07')->execute();
    }
}
