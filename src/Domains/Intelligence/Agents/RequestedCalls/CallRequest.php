<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\RequestedCalls\Contracts\CallSubject;
use Kanvas\Users\Models\Users;

/**
 * Someone asking for a voice agent to phone a person: from an agent's `request_call` tool or the
 * admin's `requestVoiceCall`. `$requester` is the person who asked, never an agent's own user.
 * `$agentId` is the calling agent's id or uuid. Who is called is a contact (`$peopleId`) or a
 * colleague (`$userId`, an active member of the company), never both.
 */
final readonly class CallRequest
{
    public function __construct(
        public Users $requester,
        public Apps $app,
        public Companies $company,
        public string $reason,
        public ?int $peopleId = null,
        public int|string|null $agentId = null,
        public ?CallSubject $subject = null,
        public bool $confirmed = false,
        public ?int $userId = null,
    ) {
    }
}
