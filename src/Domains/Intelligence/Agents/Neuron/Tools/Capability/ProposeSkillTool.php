<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Capability;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Capability\Actions\ProposeSkillFromConversationAction;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * Internal users only, enforced in three places: `RequiresSystemAgent` keeps it off customer-facing
 * agents, `RequiresHumanCaller` refuses a turn the agent runs as itself (inbound email, a wake), and the
 * action refuses a person who is not a member of the agent's company.
 */
#[AgentTool(name: 'Propose Skill', category: 'nervous_system')]
class ProposeSkillTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use TrackByInputs;

    private const string NOT_SAVED = 'Say plainly that NO skill was saved, and why.';

    protected string $name = 'propose_skill';

    protected ?string $description = 'Save a procedure the person you are talking to taught you as a skill, ONLY '
        . 'when they ask you to ("save this as a skill", "always do it this way"). Never call it on your own '
        . 'initiative. Write the procedure from this conversation as numbered steps any agent could follow, naming '
        . 'the tools to call, with no customer names, amounts or other details of this one case. It is saved as a '
        . 'draft: the company owner or an admin must approve it before you can use it, so tell the person that. '
        . 'The name of a skill you already hold proposes new text for it.';

    public function __construct(
        private readonly ?Session $session = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'name',
                type: PropertyType::STRING,
                description: 'Lowercase words joined by hyphens, e.g. "fleet-quote".',
                required: true,
            ),
            new ToolProperty(
                name: 'description',
                type: PropertyType::STRING,
                description: 'One line, at most 120 characters, saying when to use this skill.',
                required: true,
            ),
            new ToolProperty(
                name: 'instructions',
                type: PropertyType::STRING,
                description: 'The procedure as numbered steps, at most 6000 characters.',
                required: true,
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'What the person asked for, in their words. The approver reads it.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $name,
        string $description,
        string $instructions,
        ?string $reason = null,
    ): array {
        $caller = $this->humanCallerOrDenial('save a skill', self::NOT_SAVED, ['proposed' => false]);
        if (is_array($caller)) {
            return $caller;
        }

        $agent = $this->contextAgent();
        if ($agent === null) {
            return $this->denied(
                'I cannot tell which agent this skill would be for, so nothing was saved.',
                ['proposed' => false],
                guidance: self::NOT_SAVED,
            );
        }

        try {
            $request = new ProposeSkillFromConversationAction(
                agent: $agent,
                requestedBy: $caller,
                name: $name,
                description: trim($description),
                instructions: trim($instructions),
                reason: Str::trimToNull($reason),
                session: $this->session,
            )->execute();
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), ['proposed' => false], guidance: self::NOT_SAVED);
        } catch (Throwable $e) {
            report($e);

            return $this->failed('Saving the skill failed, so nothing was saved.', ['proposed' => false]);
        }

        return $this->ok(
            [
                'proposed' => true,
                'approval_request_id' => $request->getId(),
                'skill' => $request->payload['name'],
                'kind' => $request->payload['kind'],
            ],
            guidance: 'Tell the person the skill is saved as a draft, and that the company owner or an admin '
                . 'must approve it before you use it.',
        );
    }
}
