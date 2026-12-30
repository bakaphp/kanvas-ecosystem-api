<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Signals\Adapters;

use Baka\Contracts\CompanyInterface;
use Kanvas\NervousSystem\Orchestrator\Signals\Concerns\AcceptsUnsignedRequests;
use Kanvas\NervousSystem\Orchestrator\Signals\Contracts\SignalSourceAdapter;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Override;

final class EmailSignalAdapter implements SignalSourceAdapter
{
    use AcceptsUnsignedRequests;

    #[Override]
    public function parse(array $payload, ?CompanyInterface $company = null): InboundSignal
    {
        $from = $payload['from'] ?? '';
        $body = $payload['body'] ?? $payload['text'] ?? $payload['content'] ?? $payload['stripped-text'] ?? '';

        return new InboundSignal(
            source: SignalSourceEnum::EMAIL,
            kind: ProjectIngestTypeEnum::EMAIL,
            externalId: (string) ($payload['message_id'] ?? ''),
            title: (string) ($payload['subject'] ?? 'Email'),
            content: is_string($body) && ($company !== null || isset($payload['subject'])) ? $body : '',
            occurredAt: null,
            actors: is_string($from) && $from !== '' ? [['name' => '', 'email' => $from]] : [],
            metadata: [],
        );
    }
}
