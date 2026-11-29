<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentDailyCycle;
use Kanvas\NervousSystem\Capability\Approvals\SkillProposalPolicyService;
use Kanvas\NervousSystem\Capability\DataTransferObject\SkillCandidate;
use Kanvas\NervousSystem\Capability\Models\Skill;

/**
 * The recurrence gate over the nightly summary's `skills_emerged`. One day at 0.8 means the model liked
 * yesterday; the same name across several days is a pattern worth writing down.
 */
class SkillCandidateService
{
    public const int WINDOW_DAYS = 14;

    public const int MIN_DAYS = 3;

    public const float MIN_CONFIDENCE = 0.7;

    /**
     * Best first: most days, then highest mean confidence. A name already in the catalog qualifies only
     * as a revision of a live skill the agent holds with no proposal open on it; a draft, a rejected
     * draft or a skill the agent was never given is left alone.
     *
     * @return list<SkillCandidate>
     */
    public function candidatesFor(Agent $agent, Carbon $asOf): array
    {
        $candidates = [];
        foreach ($this->recurringNames($agent, $asOf) as $name => [$days, $confidence]) {
            $existing = Skill::query()
                ->availableTo($agent)
                ->where('name', $name)
                ->notDeleted()
                ->orderByDesc('companies_id')
                ->first();

            if ($existing === null || $this->isRevisable($existing, $agent)) {
                $candidates[] = new SkillCandidate(
                    $name,
                    $days,
                    $confidence,
                    $existing
                );
            }
        }

        usort(
            $candidates,
            fn (SkillCandidate $a, SkillCandidate $b): int => [count($b->days), $b->confidence]
                <=> [count($a->days), $a->confidence]
        );

        return $candidates;
    }

    /**
     * @return array<string, array{0: list<string>, 1: float}> name => [days most recent first, mean confidence]
     */
    private function recurringNames(Agent $agent, Carbon $asOf): array
    {
        $cycles = AgentDailyCycle::query()
            ->where('agent_id', $agent->getId())
            ->whereBetween('cycle_date', [
                $asOf->copy()->subDays(self::WINDOW_DAYS - 1)->toDateString(),
                $asOf->toDateString(),
            ])
            ->notDeleted()
            ->orderByDesc('cycle_date')
            ->get(['cycle_date', 'skills_emerged']);

        $seen = [];
        foreach ($cycles as $cycle) {
            foreach ((array) $cycle->skills_emerged as $emerged) {
                $name = Str::slug((string) ($emerged['name'] ?? ''));
                if (preg_match(Skill::NAME_PATTERN, $name) !== 1) {
                    continue;
                }

                $seen[$name]['days'][$cycle->cycle_date->toDateString()] = true;
                $seen[$name]['confidences'][] = (float) ($emerged['confidence'] ?? 0);
            }
        }

        $recurring = [];
        foreach ($seen as $name => $evidence) {
            $confidence = array_sum($evidence['confidences']) / count($evidence['confidences']);
            if (count($evidence['days']) >= self::MIN_DAYS && $confidence > self::MIN_CONFIDENCE) {
                $recurring[$name] = [array_keys($evidence['days']), round($confidence, 3)];
            }
        }

        return $recurring;
    }

    private function isRevisable(Skill $skill, Agent $agent): bool
    {
        return $skill->is_active
            && $skill->pendingApproval(SkillProposalPolicyService::APPROVAL_TYPE) === null
            && $skill->isHeldBy($agent);
    }
}
