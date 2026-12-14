<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

final readonly class CampaignAudience
{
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
     * The person the first eligible row is about: who a test send is rendered for.
     */
    public function firstPerson(): ?People
    {
        $row = $this->eligible[0] ?? null;
        if ($row === null) {
            return null;
        }

        $candidate = $this->candidates->get((int) ($row['lead_id'] ?? $row['people_id']));

        return $candidate instanceof Lead ? $candidate->people : $candidate;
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
