<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Services\AgentConversationBudget;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Support\MentionHandle;
use Kanvas\NervousSystem\Project\Actions\PostProjectMessageAction;
use Kanvas\NervousSystem\Project\Enums\ProjectStatusEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Services\ProjectMentionTriggerService;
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
    private const int MENTION_LIMIT = 4000;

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
        $projects = Project::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->whereHas(
                'members',
                fn ($members) => $members->agents()
                    ->fromApp($this->app)
                    ->fromCompany($this->company)
                    ->where('is_active', true)
                    ->where('agent_id', $operator->getId()),
            );
        $matches = $projects->clone()
            ->where(ctype_digit($project) ? 'id' : 'title', $project)
            ->limit(2)
            ->get();

        if ($matches->isEmpty()) {
            $open = $projects->whereNotIn('status', ProjectStatusEnum::terminalStatusValues())
                ->orderBy('title')
                ->toBase()
                ->get(['id', 'title'])
                ->map(fn ($row) => (array) $row)
                ->all();

            return $this->notFound(payload: [
                'success' => false,
                'error' => 'Project not found in this company or Operator is not a member.',
                'projects' => $open,
            ], guidance: 'Choose an open project by ID or ask the person which project they mean.');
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

        $handle = MentionHandle::forUser(user: $pm->user, app: $this->app);
        if ($handle === null) {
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

        if (AgentConversationBudget::isSpent($channel)) {
            return $this->denied('The project channel conversation budget is spent. The PM was not told.');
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

        $text = MentionHandle::neutralizeOthers(content: $request, recipient: $pm->user, app: $this->app);
        $content = "@{$handle} " . self::RESPONSIBILITY . "\n" . $text;
        $author = $this->contextAgent()->user ?? $target->user;
        $draft = new Message()->setRelations(['user' => $author, 'app' => $this->app, 'company' => $this->company]);
        $draft->message = ['content' => $content, 'from_ia' => true];
        // Message::contentText() reads the original JSON, even for an unsaved draft.
        $draft->syncOriginal();
        $trigger = new ProjectMentionTriggerService()->buildTrigger($draft);
        // WakeAgentForProjectJob uses Str::limit, which counts wide characters twice.
        if (mb_strwidth($trigger, 'UTF-8') > self::MENTION_LIMIT) {
            return $this->invalidArgs(
                'The PM wake exceeds the ' . self::MENTION_LIMIT . '-character limit including prefixes. '
                . 'Shorten or split the request.',
            );
        }

        $post = new PostProjectMessageAction(
            project: $target,
            verb: 'note',
            content: $content,
            author: $author,
            fromIa: true,
            channel: $channel,
        );
        $publish = static function () use ($post, $files): Message {
            $message = $post->execute();
            foreach ($files as $file) {
                $message->addFile(files: $file, fieldName: 'attachment_' . $file->getId());
            }

            return $message;
        };

        // The created observer queues mention parsing; the channel and files must already be visible.
        $message = Event::defer(
            $files->isEmpty()
                ? $publish
                : static fn () => DB::connection('social')->transaction(
                    static fn () => DB::connection('ecosystem')->transaction($publish),
                ),
            ['eloquent.created: ' . Message::class],
        );

        return $this->ok(['message_id' => $message->getId()]);
    }
}
