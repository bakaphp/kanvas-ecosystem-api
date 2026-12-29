<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\DataTransferObject;

use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryTargetEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryTargets;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Project\Models\Project;
use Spatie\LaravelData\Data;

class MeetingDelivery extends Data
{
    public function __construct(
        public readonly Meeting $meeting,
        public readonly MeetingDeliveryTargetEnum $target,
        public readonly ?Project $project = null,
        public readonly ?Agent $agent = null,
        public readonly bool $includeTranscript = true,
        public readonly bool $isAutomatic = false,
    ) {
    }

    /**
     * The target is looked up inside the meeting's own app and company, so one that belongs to
     * another company is refused here, before anything is stored or sent.
     */
    public static function fromMultiple(Meeting $meeting, array $data): self
    {
        $target = MeetingDeliveryTargetEnum::from((string) $data['target']);
        $targetId = (int) ($data['target_id'] ?? 0);

        if ($target->needsTargetId() && $targetId <= 0) {
            throw new ValidationException('A delivery to a ' . $target->value . ' needs its target_id');
        }

        if (! $target->needsTargetId() && $targetId > 0) {
            throw new ValidationException('A delivery to ' . $target->value . ' takes no target_id');
        }

        return new self(
            meeting: $meeting,
            target: $target,
            project: $target === MeetingDeliveryTargetEnum::PROJECT
                ? MeetingDeliveryTargets::project($meeting, $targetId)
                : null,
            agent: $target === MeetingDeliveryTargetEnum::AGENT
                ? MeetingDeliveryTargets::agent($meeting, $targetId)
                : null,
            includeTranscript: (bool) ($data['include_transcript'] ?? true),
            isAutomatic: (bool) ($data['is_automatic'] ?? false),
        );
    }

    public function targetId(): int
    {
        return (int) ($this->project?->getId() ?? $this->agent?->getId() ?? 0);
    }
}
