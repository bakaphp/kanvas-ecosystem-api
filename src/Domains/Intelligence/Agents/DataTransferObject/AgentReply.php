<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\DataTransferObject;

/**
 * What a reply turn produced: the text that is sent, and the turn's own answer, which a structured
 * agent's record is kept from (`response_json` on the filed reply).
 */
final readonly class AgentReply
{
    public function __construct(
        public string $text,
        public string $raw,
    ) {
    }
}
