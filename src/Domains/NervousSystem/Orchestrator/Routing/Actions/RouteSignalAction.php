<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Project\Models\Project;

class RouteSignalAction
{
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
            return RoutingDecision::approval($matched[0], 1.0, 'confirmation_required');
        }

        $pool = $matched !== [] ? $matched : array_map(RoutingCandidate::forProject(...), $projects);
        $classification = new ClassifySignalAction($this->signal, $this->app)->execute($pool);

        $target = $classification->candidate;
        if ($target === null) {
            return RoutingDecision::triage(0.0, $recordMatches === [] ? 'unmatched' : 'ambiguous_records');
        }

        return $classification->confidence >= self::APPROVAL_FLOOR
            ? RoutingDecision::approval($target, $classification->confidence, 'confirmation_required')
            : RoutingDecision::triage($classification->confidence, 'low_confidence', $target);
    }
}
