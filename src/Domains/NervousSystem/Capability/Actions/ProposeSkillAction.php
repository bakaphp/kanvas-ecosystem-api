<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\DataTransferObject\SkillCandidate;
use Kanvas\NervousSystem\Capability\Enums\SkillConfigurationEnum;
use Kanvas\NervousSystem\Capability\Enums\SkillProposalKindEnum;
use Kanvas\NervousSystem\Capability\Services\SkillCandidateService;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Throwable;

/**
 * How an agent learns a skill on its own, never live until a person approves it. Runs after the nightly
 * summary; takes the best candidate the recurrence gate offers, has it written up, and opens an approval
 * on it. The other path is a staff member asking in a conversation (ProposeSkillFromConversationAction).
 *
 * Every attempt costs a model call, so attempts are what is rate-limited: one per agent per week, and a
 * name tried in the last month steps aside so a name the model keeps declining does not block the rest.
 */
class ProposeSkillAction
{
    public const string ATTEMPT_EVENT = 'agent.skill.proposal_attempted';

    public const string SOURCE = 'nightly';

    private const int ATTEMPT_EVERY_DAYS = 7;

    private const int RETRY_NAME_AFTER_DAYS = 30;

    /** Outlasts ProposeAgentSkillJob's 600-second timeout. */
    private const int LOCK_SECONDS = 660;

    public function __construct(private readonly Agent $agent, private readonly Carbon $asOf)
    {
    }

    public function execute(): ?ApprovalRequest
    {
        $enabled = $this->agent->app->getBool(SkillConfigurationEnum::PROPOSALS->value, default: true);
        if (! $this->agent->is_active || ! $enabled) {
            return null;
        }

        return Cache::lock('agent-skill-proposal:' . $this->agent->getId(), self::LOCK_SECONDS)
            ->get(fn (): ?ApprovalRequest => $this->propose()) ?: null;
    }

    private function propose(): ?ApprovalRequest
    {
        $attempts = $this->recentAttempts();
        $weekStart = Carbon::now()->subDays(self::ATTEMPT_EVERY_DAYS);
        if ($attempts->contains(fn (Event $attempt): bool => $attempt->occurred_at->gt($weekStart))) {
            return null;
        }

        $tried = $attempts->map(fn (Event $attempt): string => (string) ($attempt->payload['name'] ?? ''))->all();
        $candidate = collect(new SkillCandidateService()->candidatesFor($this->agent, $this->asOf))
            ->first(fn (SkillCandidate $candidate): bool => ! in_array($candidate->name, $tried, true));

        if (! $candidate instanceof SkillCandidate) {
            return null;
        }

        $kind = SkillProposalKindEnum::forExisting($candidate->existing);

        $outcome = 'invalid';
        $detail = null;

        try {
            $draft = new AuthorSkillProposalAction($this->agent, $candidate)->execute();
            if ($draft === null) {
                $outcome = 'nothing_to_propose';

                return null;
            }

            $request = new OpenSkillProposalAction(
                agent: $this->agent,
                name: $candidate->name,
                existing: $candidate->existing,
                draft: $draft,
                requestedBy: $this->agent->user,
                provenance: [
                    'source' => self::SOURCE,
                    'evidence_days' => $candidate->days,
                    'confidence' => $candidate->confidence,
                ],
            )->execute();
            $outcome = 'proposed';
            $detail = (string) $request->getId();

            return $request;
        } catch (ValidationException $e) {
            $detail = $e->getMessage();

            return null;
        } catch (Throwable $e) {
            $outcome = 'failed';
            $detail = $e->getMessage();

            throw $e;
        } finally {
            $this->recordAttempt(
                $candidate,
                $kind,
                outcome: $outcome,
                detail: $detail
            );
        }
    }

    /**
     * @return Collection<int, Event>
     */
    private function recentAttempts(): Collection
    {
        return Event::query()
            ->where('apps_id', $this->agent->apps_id)
            ->where('source_entity_type', Agent::class)
            ->where('source_entity_id', $this->agent->getId())
            ->where('event_type', self::ATTEMPT_EVENT)
            ->where('occurred_at', '>=', Carbon::now()->subDays(self::RETRY_NAME_AFTER_DAYS))
            ->get(['payload', 'occurred_at']);
    }

    private function recordAttempt(
        SkillCandidate $candidate,
        SkillProposalKindEnum $kind,
        string $outcome,
        ?string $detail = null
    ): void {
        new AppendEventAction(new EventData(
            app: $this->agent->app,
            company: $this->agent->company,
            sourceDomain: 'NervousSystem.Capability',
            eventType: self::ATTEMPT_EVENT,
            sourceEntityType: Agent::class,
            sourceEntityId: $this->agent->getId(),
            actorType: 'System',
            payload: [
                'name' => $candidate->name,
                'kind' => $kind->value,
                'outcome' => $outcome,
                'detail' => $detail,
                'evidence_days' => $candidate->days,
                'confidence' => $candidate->confidence,
            ],
        ))->execute();
    }
}
