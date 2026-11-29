<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\DataTransferObject;

use Kanvas\NervousSystem\Capability\Models\Skill;

/**
 * A skill name that cleared the recurrence gate. `existing` is the live skill of that name the agent
 * holds, when the proposal would revise it rather than create one.
 */
final readonly class SkillCandidate
{
    /**
     * @param list<string> $days Y-m-d, most recent first
     */
    public function __construct(
        public string $name,
        public array $days,
        public float $confidence,
        public ?Skill $existing = null,
    ) {
    }
}
