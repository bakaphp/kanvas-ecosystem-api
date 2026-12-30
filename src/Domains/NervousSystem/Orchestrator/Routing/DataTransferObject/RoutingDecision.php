<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject;

use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingOutcomeEnum;
use Kanvas\NervousSystem\Project\Models\Project;

final readonly class RoutingDecision
{
    public function __construct(
        public RoutingOutcomeEnum $outcome,
        public ?RoutingCandidate $target,
        public float $confidence,
        public string $reason,
    ) {
    }

    public static function forward(RoutingCandidate $target, float $confidence, string $reason): self
    {
        return new self(
            RoutingOutcomeEnum::FORWARD,
            $target,
            $confidence,
            $reason
        );
    }

    public static function approval(
        Project|RoutingCandidate $project,
        float $confidence,
        string $reason
    ): self {
        return new self(
            RoutingOutcomeEnum::APPROVAL,
            $project instanceof Project ? RoutingCandidate::forProject($project) : $project,
            $confidence,
            $reason
        );
    }

    public static function triage(float $confidence, string $reason, ?RoutingCandidate $suggestion = null): self
    {
        return new self(
            RoutingOutcomeEnum::TRIAGE,
            $suggestion,
            $confidence,
            $reason
        );
    }

    public static function drop(string $reason): self
    {
        return new self(
            RoutingOutcomeEnum::DROP,
            null,
            0.0,
            $reason
        );
    }

    public function project(): ?Project
    {
        return $this->target?->project();
    }
}
