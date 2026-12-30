<?php

declare(strict_types=1);

namespace Tests\Communication\Fixtures;

use Kanvas\Guild\Leads\Contracts\LeadEmailBlocks;
use Kanvas\Guild\Leads\Models\Lead;
use Override;

final class FakeLeadEmailBlocks implements LeadEmailBlocks
{
    #[Override]
    public function placeholders(): array
    {
        return ['[FILLED]', '[UNFILLED]'];
    }

    #[Override]
    public function blocksFor(Lead $lead, string $text): array
    {
        return [
            '[FILLED]' => [
                'html' => '<b>' . $lead->getId() . '</b>',
                'text' => 'car',
                'items' => [['title' => 'car', 'photo' => 'https://example.com/car.jpg']],
            ],
        ];
    }
}
