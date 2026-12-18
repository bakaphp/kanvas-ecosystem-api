<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class EventSubscription extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly Agent $agent,
        public readonly string $eventType,
        public readonly ?string $instruction = null,
        public readonly bool $isActive = true,
    ) {
    }

    public static function fromMultiple(
        AppInterface $app,
        Users $user,
        CompanyInterface $company,
        array $data,
    ): self {
        /** @var Agent $agent */
        $agent = Agent::getByIdFromCompanyApp((int) $data['agent_id'], $company, $app);

        return new self(
            app: $app,
            company: $company,
            user: $user,
            agent: $agent,
            eventType: trim((string) $data['event_type']),
            instruction: Str::trimToNull($data['instruction'] ?? null),
            isActive: (bool) ($data['is_active'] ?? true),
        );
    }
}
