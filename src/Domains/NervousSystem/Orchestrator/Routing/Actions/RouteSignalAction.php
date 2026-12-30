<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingOutcomeEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * The routing cascade end to end: deterministic match (a) → LLM classify (b) → confidence bands
 * → a RoutingDecision the job acts on.
 *
 * Deterministic matches are the CRM records an outside attendee belongs to (passed in, deals first)
 * plus the projects an attendee is a member of. A sole match forwards without an LLM call. Several
 * matches narrow the pool; a competing CRM destination needs explicit human confirmation.
 */
class RouteSignalAction
{
    private const float AUTO_FORWARD = 0.7;
    private const float APPROVAL_FLOOR = 0.4;

    public function __construct(
        private readonly InboundSignal $signal,
        private readonly Apps $app,
    ) {
    }

    /**
     * @param list<Project> $projects the company's open projects
     * @param list<RoutingCandidate> $recordMatches CRM records an outside attendee belongs to, in priority order
     */
    public function execute(array $projects, array $recordMatches = []): RoutingDecision
    {
        if ($projects === [] && $recordMatches === []) {
            return RoutingDecision::triage(0.0, 'no_candidates');
        }

        $projectMatches = array_map(
            RoutingCandidate::forProject(...),
            new MatchSignalToProjectsAction($this->signal)->execute($projects)
        );

        $matched = [...$recordMatches, ...$projectMatches];
        if (count($matched) === 1) {
            return RoutingDecision::forward($matched[0], 1.0, $this->matchReason($matched[0]));
        }

        $pool = $matched !== [] ? $matched : array_map(RoutingCandidate::forProject(...), $projects);
        $classification = new ClassifySignalAction($this->signal, $this->app)->execute($pool);

        if ($recordMatches !== [] && $classification->candidate?->project() === null) {
            return new RoutingDecision(
                $classification->candidate === null ? RoutingOutcomeEnum::TRIAGE : RoutingOutcomeEnum::APPROVAL,
                $classification->candidate,
                $classification->confidence,
                'ambiguous_record',
            );
        }

        $project = $classification->candidate?->project();
        if ($project === null) {
            return RoutingDecision::triage(0.0, 'no_selection');
        }

        return match (true) {
            $classification->confidence >= self::AUTO_FORWARD
                => RoutingDecision::forward(RoutingCandidate::forProject($project), $classification->confidence, $classification->reason),
            $classification->confidence >= self::APPROVAL_FLOOR
                => RoutingDecision::approval($project, $classification->confidence, $classification->reason),
            default
            => RoutingDecision::triage($classification->confidence, $classification->reason),
        };
    }

    private function matchReason(RoutingCandidate $match): string
    {
        return $match->project() !== null
            ? 'Deterministic: a project member attended.'
            : sprintf('Deterministic: an attendee belongs to %s.', $match->key());
    }
}
