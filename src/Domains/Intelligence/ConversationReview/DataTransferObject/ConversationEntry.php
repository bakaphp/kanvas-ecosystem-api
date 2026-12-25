<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;

/**
 * One message the customer sent or could read, or one round of tools (no sender).
 */
final readonly class ConversationEntry
{
    /**
     * @param list<ToolRun> $tools
     */
    public function __construct(
        public int $id,
        public Carbon $at,
        public ?MessageSenderTypeEnum $sender,
        public string $text = '',
        public string $channel = '',
        public ?int $agentId = null,
        public ?string $deliveryError = null,
        public array $tools = [],
    ) {
    }

    public function fromCustomer(): bool
    {
        return $this->sender === MessageSenderTypeEnum::CONTACT;
    }

    public function fromAgent(): bool
    {
        return $this->sender === MessageSenderTypeEnum::AGENT;
    }

    public function isMessage(): bool
    {
        return $this->sender !== null;
    }
}
