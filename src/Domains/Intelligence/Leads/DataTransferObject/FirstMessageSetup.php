<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\DataTransferObject;

use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Who writes a company's first message, with the limits its own configuration puts on it.
 */
final readonly class FirstMessageSetup
{
    /**
     * @param array<string, mixed> $params what AgentReachOutAction reads: `lead_source_allowlist`, `from`
     */
    public function __construct(
        public Agent $agent,
        public array $params = [],
    ) {
    }

    public function allowsSourceOf(Lead $lead): bool
    {
        $allowed = array_map('strtolower', (array) ($this->params['lead_source_allowlist'] ?? []));

        return $allowed === [] || in_array(strtolower((string) $lead->source?->name), $allowed, true);
    }
}
