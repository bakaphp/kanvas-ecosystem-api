<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Support\ConversationProject;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Switch Project', category: 'nervous_system')]
class SwitchProjectTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;

    protected string $name = 'switch_project';

    protected ?string $description = 'Make one of your projects the one this conversation works on, when the person '
        . 'names it ("check the recipe book project", "let\'s work on Budget Tracker", "go to project 12"). From then '
        . 'on every turn of this conversation loads that project\'s board, and you use its project_id, until the '
        . 'person names another. Accepts the project id, its title or the app\'s name or repository. When it matches '
        . 'several or none, it lists your projects: ask which one, or, for a new app, create its project with '
        . 'create_nervous_system_project.';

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
                name: 'project',
                type: PropertyType::STRING,
                description: 'The project id, its title, or the app\'s name or repository, as the person said it.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $project): array
    {
        $agent = $this->contextAgent();

        if ($agent === null || $this->session === null) {
            return $this->denied('Only a project manager in a conversation can switch the project it works on.');
        }

        $projects = Project::query()->managedBy($agent)->orderByDesc('id')->get();

        $matches = $this->matching($projects, $project);

        if ($matches->count() !== 1) {
            return $this->notFound(
                [
                    'success' => false,
                    'error' => ($matches->isEmpty() ? 'None of your projects is "' : 'Several of your projects match "')
                        . trim($project) . '". The conversation stays where it was.',
                ],
                guidance: 'Ask the person which one they mean, from this list: '
                    . $this->roster($matches->isEmpty() ? $projects : $matches)
                    . '. A new app gets its own project: create it with create_nervous_system_project, named after '
                    . 'the app ("<App name> App").',
            );
        }

        /** @var Project $chosen */
        $chosen = $matches->first();
        ConversationProject::focus($this->session, $chosen);

        return $this->ok(
            [
                'project_id' => $chosen->getId(),
                'title' => $chosen->title,
                'objective' => $chosen->objective,
                'status' => $chosen->status,
                'completion_pct' => (int) $chosen->completion_pct,
            ],
            'This conversation now works on project ' . $chosen->getId() . ' ("' . $chosen->title . '"): its board is '
                . 'loaded on every turn. Tell the person in one line, then do what they asked on it.'
        );
    }

    /**
     * An id, else the name with or without its trailing "app": "recipe-book-app" is the project
     * "Recipe Book App", and "Budget Tracker" is "Budget Tracker App".
     *
     * @param Collection<int, Project> $projects
     *
     * @return Collection<int, Project>
     */
    private function matching(Collection $projects, string $asked): Collection
    {
        $asked = trim($asked);

        $id = ltrim($asked, '#');

        if (ctype_digit($id)) {
            return $projects
                ->filter(fn (Project $project): bool => $project->getId() === (int) $id)
                ->values();
        }

        $name = $this->bareName($asked);

        if ($name === '') {
            return new Collection();
        }

        $titled = $projects->mapWithKeys(
            fn (Project $project): array => [$project->getId() => $this->bareName((string) $project->title)]
        );

        foreach ([
            fn (string $title): bool => $title === $name,
            fn (string $title): bool => str_contains($title, $name),
            // "the budget tracker project" names "Budget Tracker App" with words around it.
            fn (string $title): bool => strlen($title) >= 3 && str_contains($name, $title),
        ] as $matches) {
            $found = $projects->filter(fn (Project $project): bool => $matches($titled[$project->getId()]))->values();

            if ($found->isNotEmpty()) {
                return $found;
            }
        }

        return new Collection();
    }

    private function bareName(string $name): string
    {
        return (string) preg_replace('/-(project|app)$/', '', Str::slug($name));
    }

    /**
     * @param Collection<int, Project> $projects
     */
    private function roster(Collection $projects): string
    {
        return $projects->isEmpty()
            ? 'you manage no project yet'
            : $projects
                ->map(fn (Project $project): string => $project->getId() . ' "' . $project->title . '"')
                ->implode(', ');
    }
}
