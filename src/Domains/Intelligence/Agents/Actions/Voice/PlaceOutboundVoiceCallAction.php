<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Voice;

use Illuminate\Support\Facades\Http;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Exceptions\VoiceRuntimeUnreachableException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\VoiceRuntimeConfig;
use Throwable;

use function Sentry\captureException;

/**
 * Have the external voice runtime phone a number as this agent (`POST /outbound`). The agent
 * speaks with its own voice config and dials from its own number. The runtime answers as soon
 * as Twilio accepts the call; the conversation happens later, on the runtime.
 *
 * `$context` fills the agent's `{{placeholders}}` and reaches the bot as the call context
 * (`people_id`, `call_brief`, ...). `$idempotencyKey` makes the runtime refuse a repeat (409).
 * `$statusUrl` gets the runtime's call status posts.
 *
 * The runtime endpoint and bearer token come from the environment (VoiceRuntimeConfig).
 */
class PlaceOutboundVoiceCallAction
{
    // E.164: leading +, first digit 1-9, up to 15 digits total.
    private const string E164 = '/^\+[1-9]\d{6,14}$/';

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        private readonly Agent $agent,
        private readonly string $toNumber,
        private readonly array $context = [],
        private readonly ?string $idempotencyKey = null,
        private readonly ?string $statusUrl = null,
    ) {
    }

    public static function isE164(string $number): bool
    {
        return preg_match(self::E164, $number) === 1;
    }

    /**
     * @return array<string, mixed> the runtime's call record (call_id, twilio_sid, status, to, tenant_id)
     */
    public function execute(): array
    {
        if (! self::isE164($this->toNumber)) {
            throw new ValidationException(
                "The number to call must be in E.164 format, e.g. +15551234567 (got '{$this->toNumber}')."
            );
        }

        if (! VoiceRuntimeConfig::isConfigured()) {
            throw new ValidationException(
                'The voice runtime is not configured. '
                    . 'Set VOICE_RUNTIME_URL and VOICE_RUNTIME_API_TOKEN in the environment.'
            );
        }

        try {
            $response = Http::withToken(VoiceRuntimeConfig::apiToken())
                ->acceptJson()
                ->timeout(20)
                ->post(VoiceRuntimeConfig::url() . '/outbound', $this->payload());
        } catch (Throwable $e) {
            // Network / DNS / timeout reaching the runtime — track it, surface calm copy.
            captureException($e);

            throw new VoiceRuntimeUnreachableException('Could not reach the voice runtime: ' . $e->getMessage());
        }

        if ($response->failed()) {
            // Surface the runtime's own error detail (FastAPI sends `detail`).
            $detail = $response->json('detail') ?? $response->body();
            $detail = is_array($detail) ? json_encode($detail) : (string) $detail;

            throw new ValidationException(
                "The voice runtime rejected the call (HTTP {$response->status()}): {$detail}"
            );
        }

        return $response->json() ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $runSpec = ['agent_id' => $this->agent->uuid];
        if ($this->context !== []) {
            $runSpec['context'] = $this->context;
        }

        // The runtime requires a tenant id; the company uuid keeps the call attributable without
        // leaking internal ids.
        $payload = [
            'to' => $this->toNumber,
            'tenant_id' => $this->agent->company->uuid,
            'run_spec' => $runSpec,
        ];
        if ($this->idempotencyKey !== null) {
            $payload['idempotency_key'] = $this->idempotencyKey;
        }
        if ($this->statusUrl !== null) {
            $payload['callbacks'] = ['status_url' => $this->statusUrl];
        }

        return $payload;
    }
}
