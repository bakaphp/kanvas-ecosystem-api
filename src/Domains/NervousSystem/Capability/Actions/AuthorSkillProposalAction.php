<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\NervousSystem\Capability\DataTransferObject\SkillCandidate;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\NervousSystem\DailyLearning\Repositories\AgentDayConversationsRepository;
use Kanvas\NervousSystem\DailyLearning\Services\DailyLearningPromptBuilderService;
use Laravel\Ai\Responses\StructuredAgentResponse;

use function Laravel\Ai\agent;

/**
 * The second model call of the learning loop: the nightly summary only names a pattern, this reads the
 * conversations behind the name and writes the procedure. Null means there is nothing to propose: the
 * catalog already covers it, or the skill being revised is still right.
 */
class AuthorSkillProposalAction
{
    /** The most recent days the name emerged on; older ones add cost, rarely new steps. */
    private const int EVIDENCE_DAYS = 3;

    private const int MAX_TRANSCRIPT_CHARS = 40000;

    public function __construct(
        private readonly Agent $agent,
        private readonly SkillCandidate $candidate
    ) {
    }

    /**
     * @return array{description: string, instructions: string}|null
     */
    public function execute(): ?array
    {
        $transcript = $this->transcript();
        if ($transcript === '') {
            return null;
        }

        $llm = AgentProviderService::llm($this->agent, config('nervous-system.skills.authoring_model'));

        /** @var StructuredAgentResponse $response */
        $response = agent(
            schema: fn ($schema): array => [
                'covered_by' => $schema->string()
                    ->description('Name of an existing skill that already covers this procedure, or empty.'),
                'unchanged' => $schema->boolean()
                    ->description('Revising only: true when the current text already matches the conversations.'),
                'description' => $schema->string()
                    ->description(
                        'One line, at most ' . Skill::MAX_DESCRIPTION_LENGTH . ' characters: when to use this skill.'
                    )
                    ->required(),
                'instructions' => $schema->string()
                    ->description('The procedure, at most ' . Skill::MAX_INSTRUCTIONS_LENGTH . ' characters.')
                    ->required(),
            ],
        )->prompt(
            $this->prompt($transcript),
            provider: $llm->provider(),
            model: $llm->model,
            timeout: 220,
        );

        $draft = $response->structured;
        if (filled($draft['covered_by'] ?? null) || ($draft['unchanged'] ?? false) === true) {
            return null;
        }

        return [
            'description' => trim((string) ($draft['description'] ?? '')),
            'instructions' => trim((string) ($draft['instructions'] ?? '')),
        ];
    }

    private function transcript(): string
    {
        $builder = new DailyLearningPromptBuilderService();
        $blocks = [];
        foreach (array_slice($this->candidate->days, 0, self::EVIDENCE_DAYS) as $day) {
            $conversations = AgentDayConversationsRepository::forDay($this->agent, Carbon::parse($day));
            if ($conversations->isNotEmpty()) {
                $blocks[] = "[Day {$day}]\n" . $builder->transcript($conversations);
            }
        }

        return mb_substr(implode("\n\n", $blocks), 0, self::MAX_TRANSCRIPT_CHARS);
    }

    private function prompt(string $transcript): string
    {
        $existing = $this->candidate->existing;
        $catalog = Skill::query()
            ->availableTo($this->agent)
            ->active()
            ->where('name', '!=', $this->candidate->name)
            ->orderBy('name')
            ->limit(30)
            ->get(['name', 'description'])
            ->map(fn (Skill $skill): string => "- {$skill->name}: {$skill->description}")
            ->implode("\n");

        $task = $existing === null
            ? "Write the skill \"{$this->candidate->name}\": the procedure this agent kept following across these days."
            : "The agent holds the skill \"{$this->candidate->name}\" below. Revise it to match what the conversations "
                . "show the agent actually had to do. If it already does, set unchanged to true.\n\n"
                . "CURRENT DESCRIPTION: {$existing->description}\nCURRENT INSTRUCTIONS:\n{$existing->instructions()}";

        return <<<PROMPT
            You write skills for {$this->agent->name}, an AI agent of this company. A skill is a short procedure
            the agent loads when a task matches its description and then follows step by step.

            {$task}

            Rules:
            - Numbered, imperative steps a different agent could follow. Name the tools it should call when the
              conversations show them.
            - Only what the conversations show. Never invent a policy, a price, a deadline or a tool.
            - No customer or employee names, emails, phone numbers, ids, amounts or other personal data: the
              skill is for every future case, not this one.
            - Written to be picked up mid-procedure: a later turn may reload it after some steps are done.
            - The description says when to use the skill, so the agent can pick it from a list.
            - If one of the company's existing skills below already covers this, put its name in covered_by.

            EXISTING SKILLS:
            {$catalog}

            CONVERSATIONS:
            {$transcript}
            PROMPT;
    }
}
