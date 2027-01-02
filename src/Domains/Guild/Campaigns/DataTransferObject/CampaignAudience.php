<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

final readonly class CampaignAudience
{
    public const string NOBODY_TO_EMAIL = 'Nobody in this audience can be emailed, so there is nothing to test. '
        . 'Nothing was sent. Check leadCampaignAudience for who was left out and why.';

    /**
     * @param array<int, array<string, mixed>> $eligible  resolver rows, each person's own attachment_urls and variables merged in
     * @param array<int, array<string, mixed>> $excluded  resolver rows; compliance_status says why
     * @param list<string> $unmatchedFiles  uploaded files that matched nobody
     * @param Collection<int, Lead|People> $candidates  what was loaded, keyed by id
     */
    public function __construct(
        public array $eligible,
        public array $excluded,
        public array $unmatchedFiles,
        public Collection $candidates,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->eligible === [];
    }

    /**
     * Who the first eligible row is about: whose details a test send and a preview are filled with.
     */
    public function firstRecipient(): Lead|People|null
    {
        $row = $this->eligible[0] ?? null;
        if ($row === null) {
            return null;
        }

        return $this->candidates->get((int) ($row['lead_id'] ?? $row['people_id']));
    }

    public function firstPerson(): ?People
    {
        $recipient = $this->firstRecipient();

        return $recipient instanceof Lead ? $recipient->people : $recipient;
    }

    /**
     * @return array{eligible_count: int, excluded: array<int, array<string, mixed>>, unmatched_files: list<string>}
     */
    public function toArray(): array
    {
        return [
            'eligible_count' => count($this->eligible),
            'excluded' => array_map(static fn (array $row): array => [
                'lead_id' => $row['lead_id'] ?? null,
                'people_id' => $row['people_id'] ?: null,
                'name' => $row['name'] ?? null,
                'reason' => $row['compliance_status'],
            ], $this->excluded),
            'unmatched_files' => $this->unmatchedFiles,
        ];
    }
}
