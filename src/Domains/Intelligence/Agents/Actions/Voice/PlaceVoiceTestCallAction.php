<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Voice;

use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * The admin UI's "Test call" button: the agent phones the given number through the voice runtime
 * (PlaceOutboundVoiceCallAction), and the call is noted on the agent for the readiness check.
 */
class PlaceVoiceTestCallAction
{
    public function __construct(
        private readonly Agent $agent,
        private readonly string $toNumber,
    ) {
    }

    /**
     * @return array<string, mixed> the runtime's call record (call_id, twilio_sid,
     *                              status, to, tenant_id)
     */
    public function execute(): array
    {
        $call = new PlaceOutboundVoiceCallAction($this->agent, $this->toNumber)->execute();
        $this->recordTestCall($call);

        return $call;
    }

    /**
     * The readiness check reads this. A quiet write: it is system metadata, not an edit of the agent.
     *
     * @param array<string, mixed> $call
     */
    private function recordTestCall(array $call): void
    {
        $voice = $this->agent->voice_config ?? [];
        $voice['last_test_call'] = [
            'at' => now()->toIso8601String(),
            'call_id' => $call['call_id'] ?? null,
        ];

        $this->agent->voice_config = $voice;
        $this->agent->saveQuietly();
    }
}
