<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Models\Agent as AgentRecord;
use Kanvas\Intelligence\Agents\Neuron\Contracts\AnswersAsTool;
use Kanvas\Intelligence\Agents\Neuron\Factories\NeuronAgentFactory;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Exposes a database-backed Neuron agent as a callable Neuron tool.
 *
 * The nervous-system tool row carries agents_id instead of a PHP handler.
 * This adapter resolves that agent at runtime and forwards the parent turn
 * context so the child sees the same entity, lead, user, and session.
 */
class DynamicSubAgentTool extends Tool
{
    private const int MAX_RUNS = 3;
    private const int MAX_RUNS_ANSWERING_AS_TOOL = 10;

    private bool $outsideContent = false;

    public function __construct(
        private readonly AgentRecord $agentRecord,
        private readonly ?Model $entity,
        private readonly Users $user,
        private readonly ?Session $session = null,
        private readonly ?Lead $currentLead = null,
        private readonly ?string $threadId = null,
        private readonly bool $unattended = false,
    ) {
        $this->name = Str::snake($this->agentRecord->name);
        $this->description = $this->agentRecord->soul
            ?? $this->agentRecord->description
            ?? $this->agentRecord->name;

        // A classifier is asked once per item (every note of a turn), a specialist once or twice per task.
        $this->setMaxRuns(
            is_a((string) $this->agentRecord->type?->handler, AnswersAsTool::class, true)
                ? self::MAX_RUNS_ANSWERING_AS_TOOL
                : self::MAX_RUNS
        );
    }

    /**
     * The turn carries nobody's rights, so neither does the agent it delegates to.
     */
    public function forUnidentifiedRequester(): static
    {
        $this->outsideContent = true;

        return $this;
    }

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'request',
                type: PropertyType::STRING,
                description: 'The complete task and relevant context for the specialist sub-agent.',
                required: true,
            ),
        ];
    }

    public function __invoke(string $request): string
    {
        // A sub-agent always runs under the parent's thread, suffixed, so its memory follows the
        // conversation that delegated to it. Without a parent thread it gets an address of its own.
        $parentThread = $this->threadId !== null && $this->threadId !== ''
            ? $this->threadId
            : 'sub-agent:' . Str::uuid()->toString();

        $agent = NeuronAgentFactory::fromAgent(
            agent: $this->agentRecord,
            entity: $this->entity,
            user: $this->user,
            threadId: $parentThread . ':sub-agent:' . $this->agentRecord->getId(),
        );

        $agent->setOutsideContentTurn($this->outsideContent);
        $agent->setUnattendedTurn($this->unattended);
        $agent->setSession($this->session);
        $agent->setCurrentLead($this->currentLead);

        if ($agent instanceof AnswersAsTool) {
            return $agent->answerAsTool($request);
        }

        $message = $agent->chat(new UserMessage($request))->getMessage();

        return ChatHelper::extractReportFromResponse($message?->getContent() ?? '');
    }
}
