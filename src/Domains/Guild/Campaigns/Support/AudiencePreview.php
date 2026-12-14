<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

final readonly class AudiencePreview
{
    public function __construct(
        public int $eligible,
        public array $samples,
        public array $exclusions,
    ) {
    }

    public function excludedCount(): int
    {
        return array_sum($this->exclusions);
    }

    public function toArray(): array
    {
        return [
            'eligible' => $this->eligible,
            'samples' => $this->samples,
            'exclusions' => $this->exclusions,
        ];
    }
}
