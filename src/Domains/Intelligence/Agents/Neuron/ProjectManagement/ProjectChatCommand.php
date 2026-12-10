<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\ProjectManagement;

use Illuminate\Database\Eloquent\Collection;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\CreateNervousSystemProjectTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Support\ConversationProject;
use Kanvas\Users\Models\Users;

/**
 * `/project <name>` typed in a PM's chat: switches the project the conversation works on, with no model
 * in between, so a misread name can never ground the turn on the wrong app. A name that matches nothing
 * is offered as a new project, created only on the person's yes in their next message.
 */
final class ProjectChatCommand
{
    private const string COMMAND = '/^\/project(?:\s+(.*))?$/is';

    private const array YES = [
        'yes', 'y', 'yeah', 'yep', 'sure', 'ok', 'okay', 'create', 'create it', 'si', 'sí', 'dale', 'claro',
    ];

    public function __construct(
        private readonly Agent $pm,
        private readonly Session $session,
        private readonly Users $human,
    ) {
    }

    /** The reply to the command, or null when the message is for the model. */
    public function answer(string $message): ?string
    {
        $text = trim($message);
        $offered = ConversationProject::takeOffer($this->session);

        if (preg_match(self::COMMAND, $text, $command) === 1) {
            return $this->switchTo(trim($command[1] ?? ''));
        }

        if ($offered !== null && $this->isYes($text)) {
            return $this->create($offered);
        }

        return null;
    }

    private function switchTo(string $asked): string
    {
        $projects = Project::query()->managedBy($this->pm)->orderByDesc('id')->get();

        if ($asked === '') {
            $current = ConversationProject::of($this->session, $this->pm);

            $on = $current === null
                ? 'This chat is not on a project yet.'
                : 'This chat is on ' . $this->name($current) . '.';

            return $on . "\n\n" . $this->roster($projects);
        }

        $matches = ConversationProject::matching($projects, $asked);

        if ($matches->count() === 1) {
            /** @var Project $project */
            $project = $matches->first();
            ConversationProject::focus($this->session, $project);

            return 'Now working on ' . $this->name($project) . '. Everything in this chat is about it until you '
                . 'switch with `/project <name>`.';
        }

        if ($matches->isNotEmpty()) {
            return 'Several projects match "' . $asked . '". Which one? Use `/project <id>`.' . "\n\n"
                . $this->list($matches);
        }

        $title = ConversationProject::appTitle($asked);

        if ($title === '') {
            return 'Which project? Use `/project <name>`.' . "\n\n" . $this->roster($projects);
        }

        ConversationProject::offer($this->session, $title);

        return 'There is no project "' . $asked . '" in Kanvas. Do you want me to create **' . $title . '**? Reply '
            . '`yes` to create it, or pick another with `/project <name>`.' . "\n\n" . $this->roster($projects);
    }

    private function create(string $title): string
    {
        $result = new CreateNervousSystemProjectTool($this->pm, $this->session)
            ->withContext(
                $this->pm->app,
                $this->pm->company,
                $this->human,
                $this->pm
            )
            ->__invoke(title: $title);

        if (isset($result['error'])) {
            return 'I could not create **' . $title . '**: ' . $result['error'];
        }

        $name = '**' . $result['title'] . '** (project #' . $result['project_id'] . ')';

        return ($result['reused'] ?? false) === true
            ? $name . ' already exists, so this chat now works on it.'
            : 'Created ' . $name . ' and switched this chat to it. Tell me what the app should do and I will '
                . 'take it from there.';
    }

    private function isYes(string $text): bool
    {
        $answer = mb_strtolower(trim($text, " \t\n\r\0\x0B.!¡"));

        return in_array($answer, self::YES, true);
    }

    private function name(Project $project): string
    {
        return '**' . $project->title . '** (project #' . $project->getId() . ')';
    }

    /**
     * @param Collection<int, Project> $projects
     */
    private function roster(Collection $projects): string
    {
        return $projects->isEmpty()
            ? 'You have no projects yet. Start one with `/project <name>`.'
            : "Your projects:\n" . $this->list($projects);
    }

    /**
     * @param Collection<int, Project> $projects
     */
    private function list(Collection $projects): string
    {
        return $projects
            ->map(fn (Project $project): string => '- #' . $project->getId() . ' ' . $project->title)
            ->implode("\n");
    }
}
