<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Contracts;

use Kanvas\Guild\Leads\Models\Lead;

/**
 * Parts of an email that are built from the lead when it leaves, where its text has a placeholder.
 */
interface LeadEmailBlocks
{
    /**
     * @return list<string>
     */
    public function placeholders(): array;

    /**
     * Only the placeholders the text has and the lead has something for. The HTML holds no line
     * break: a company's template may turn each one into a `<br>`. The items are what the block shows,
     * kept on the message for whoever reads the conversation.
     *
     * @return array<string, array{html: string, text: string, items: list<array{title: string, photo: string|null, photos: list<string>}>}>
     */
    public function blocksFor(Lead $lead, string $text): array;
}
