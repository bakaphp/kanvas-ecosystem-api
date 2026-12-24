<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * The first message we sent the customer on a lead, and who wrote it: a person when there is a user,
 * else the AI, whose agent may be unknown.
 */
final readonly class FirstAnswer
{
    public function __construct(
        public int $messageId,
        public ?int $agentId = null,
        public ?int $userId = null,
    ) {
    }

    /**
     * The message is asked before the sender the provider was handed: one sent later than it was
     * written (a reach-out held until opening time) goes out with no sender at all.
     *
     * @param array{type?: string, id?: int|null}|null $sender as the send recorded it
     */
    public static function of(Message $message, ?array $sender): self
    {
        $payload = (array) $message->getMessage();
        $senderId = (int) ($sender['id'] ?? 0) ?: null;
        $sentByUser = ($sender['type'] ?? null) === 'user' && ! ($payload['from_ia'] ?? false);

        if ($message->isFromHuman() || $sentByUser) {
            return new self(
                messageId: (int) $message->getId(),
                userId: $sentByUser ? $senderId : (int) $message->users_id,
            );
        }

        return new self(
            messageId: (int) $message->getId(),
            agentId: (int) ($payload['agent_id'] ?? 0) ?: (($sender['type'] ?? null) === 'agent' ? $senderId : null),
        );
    }

    /**
     * @param array<string, mixed> $params what a rule on the lead received
     */
    public static function fromParams(array $params): self
    {
        return new self(
            messageId: (int) ($params['message_id'] ?? 0),
            agentId: (int) ($params['agent_id'] ?? 0) ?: null,
            userId: (int) ($params['user_id'] ?? 0) ?: null,
        );
    }

    public function isFromPerson(): bool
    {
        return $this->userId !== null;
    }

    /**
     * The name the dealer knows them by, also when they are gone since. An AI message that says no
     * agent is named after the user the company's AI writes as, and the dealer's own name is the last
     * resort: a CRM still has its clock to stop.
     */
    public function answeredBy(Lead $lead): string
    {
        $name = match (true) {
            $this->isFromPerson() => Users::query()->find($this->userId)?->firstname,
            $this->agentId !== null => Agent::withTrashed()->fromApp($lead->app)->find($this->agentId)?->firstName(),
            default => null,
        };

        if (! $this->isFromPerson()) {
            // Not getAiAgentUser(): it throws when that user was deleted.
            $name = Str::trimToNull($name) ?? Users::query()->find(
                $lead->company->get(ConfigurationEnum::AI_AGENT_USER_ID->value)
            )?->firstname;
        }

        return Str::trimToNull($name) ?? $lead->company->name;
    }

    /**
     * @return array{message_id: int, agent_id: int|null, user_id: int|null}
     */
    public function toArray(): array
    {
        return [
            'message_id' => $this->messageId,
            'agent_id' => $this->agentId,
            'user_id' => $this->userId,
        ];
    }
}
