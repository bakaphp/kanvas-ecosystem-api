<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Illuminate\Support\Facades\Event;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Project\Actions\PostProjectMessageAction;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Hand Off To Project PM', category: 'nervous_system')]
class HandOffToProjectPmTool extends Tool
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use TrackByInputs;

    private const string RESPONSIBILITY = 'The PM checks the board for the same work, then creates the task and assigns it.';

    protected string $name = 'hand_off_to_project_pm';

    protected ?string $description = 'Hand a request to the PM of a project you belong to. '
        . 'The Operator never assigns the engineer itself. ' . self::RESPONSIBILITY;

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'project',
                type: PropertyType::STRING,
                description: 'Project ID or exact title.',
                required: true,
            ),
            new ToolProperty(
                name: 'request',
                type: PropertyType::STRING,
                description: 'What is needed and why.',
                required: true,
            ),
            new ArrayProperty(
                name: 'filesystem_ids',
                description: 'Files to attach to the project message.',
                required: false,
                items: new ToolProperty(
                    name: 'filesystem_id',
                    type: PropertyType::INTEGER,
                    description: 'A stored file ID.',
                ),
            ),
        ];
    }

    public function __invoke(string $project, string $request, ?array $filesystem_ids = null): array
    {
        $operator = $this->contextAgent();
        if (! $this->hasTenantContext()
            || $operator === null
            || $operator->apps_id !== $this->app->getId()
            || $operator->companies_id !== $this->company->getId()
        ) {
            return $this->denied('Operator is not in this company.');
        }

        if (trim($request) === '') {
            return $this->invalidArgs('Describe what is needed and why.');
        }

        try {
            $target = $this->memberProject(project: trim($project), operator: $operator);
            if (is_array($target)) {
                return $target;
            }

            return $this->handOff(target: $target, request: $request, ids: array_unique($filesystem_ids ?? []));
        } catch (Throwable $e) {
            report($e);

            return $this->failed('Could not complete the handoff to the project PM.');
        }
    }

    private function memberProject(string $project, Agent $operator): Project|array
    {
        $matches = Project::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where(ctype_digit($project) ? 'id' : 'title', $project)
            ->whereHas(
                'members',
                fn ($members) => $members->agents()
                    ->fromApp($this->app)
                    ->fromCompany($this->company)
                    ->where('is_active', true)
                    ->where('agent_id', $operator->getId()),
            )
            ->limit(2)
            ->get();

        if ($matches->isEmpty()) {
            return $this->denied('Project not found in this company or Operator is not a member.');
        }

        if ($matches->count() > 1) {
            return $this->invalidArgs('Multiple projects have that title. Specify the project ID.');
        }

        return $matches->first();
    }

    private function handOff(Project $target, string $request, array $ids): array
    {
        $pm = $target->pmAgent()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->first();
        if (! $pm?->user || ! Agent::reachedByMention($pm->user_id, $this->app, $this->company)?->is($pm)) {
            return $this->denied('This project has no reachable PM.');
        }

        $handle = trim($pm->user->getAppProfile($this->app)->displayname);
        if (! preg_match('/^[\p{L}\p{N}._+\-]+$/u', $handle)) {
            return $this->denied('The project PM has no usable mention handle.');
        }

        $channel = $target->defaultChannel()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('entity_id', $target->getId())
            ->where('entity_namespace', Project::class)
            ->first();
        if ($target->default_channel_id !== null && $channel === null) {
            return $this->denied('The project channel is unavailable.');
        }

        $files = Filesystem::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->whereIn('id', $ids)
            ->get();
        if ($files->count() !== count($ids)) {
            return $this->denied('One or more files were not found in this company.');
        }

        // Only the PM should be mentioned, even when the request quotes another agent.
        $text = htmlspecialchars($request, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $content = "@{$handle} " . self::RESPONSIBILITY . "\n" . str_replace('@', '＠', $text);

        // The created observer queues mention parsing; the channel and files must already be visible.
        $message = Event::defer(
            function () use ($target, $channel, $content, $files): Message {
                $message = new PostProjectMessageAction(
                    project: $target,
                    verb: 'note',
                    content: $content,
                    author: $this->contextAgent()->user,
                    fromIa: true,
                    channel: $channel,
                )->execute();

                foreach ($files as $file) {
                    $message->addFile($file, $file->name);
                }

                return $message;
            },
            ['eloquent.created: ' . Message::class],
        );

        return $this->ok(['message_id' => $message->getId()]);
    }
}
