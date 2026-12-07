<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\FactoryOrchestratorAgent;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectChatCommand;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Support\ConversationProject;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * `/project <name>` in the factory orchestrator's chat picks the app the conversation is about with no
 * model in between, and a name Kanvas does not know is offered as a new project, created only on a yes.
 */
final class ProjectChatCommandTest extends TestCase
{
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testTheCommandSwitchesTheChatAndLandsInItsTranscript(): void
    {
        $agent = $this->factoryOrchestrator();
        $this->projectFor($agent, 'Recipe Book App');
        $budget = $this->projectFor($agent, 'Budget Tracker App');
        $session = $this->conversationWith($agent);

        $reply = $this->say($agent, $session, '/project budget tracker');

        $this->assertStringContainsString('Now working on **Budget Tracker App**', $reply);
        $this->assertTrue($budget->is(ConversationProject::of($session, $agent)));
        $this->assertTrue(
            AgentConversationMessage::query()
                ->where('role', 'user')
                ->where('content', '/project budget tracker')
                ->exists(),
            'the chat reloads it and the model reads it next turn'
        );
    }

    public function testAMissingProjectIsOfferedAndCreatedOnlyOnYes(): void
    {
        $agent = $this->factoryOrchestrator();
        $session = $this->conversationWith($agent);

        $offer = $this->say($agent, $session, '/project health-records-app');

        $this->assertStringContainsString('There is no project "health-records-app"', $offer);
        $this->assertStringContainsString('**Health Records App**', $offer);
        $this->assertFalse($this->exists($agent, 'Health Records App'), 'nothing is created before the yes');

        $created = $this->say($agent, $session, 'Yes!');

        $this->assertStringContainsString('Created **Health Records App**', $created);
        $this->assertTrue($this->exists($agent, 'Health Records App'));
        $this->assertSame('Health Records App', ConversationProject::of($session, $agent)?->title);
    }

    public function testAnythingButYesDropsTheOfferAndGoesToTheModel(): void
    {
        $agent = $this->factoryOrchestrator();
        $session = $this->conversationWith($agent);
        $command = new ProjectChatCommand($agent, $session, static::$cachedUser);

        $command->answer('/project quorum');

        $this->assertNull($command->answer('what does it do?'));
        $this->assertNull($command->answer('yes'), 'the offer was answered once and is gone');
        $this->assertFalse($this->exists($agent, 'Quorum App'));
    }

    public function testSeveralMatchesAskWhichAndNoNameListsTheProjects(): void
    {
        $agent = $this->factoryOrchestrator();
        $one = $this->projectFor($agent, 'Board One');
        $this->projectFor($agent, 'Board Two');
        $session = $this->conversationWith($agent);
        $command = new ProjectChatCommand($agent, $session, static::$cachedUser);

        $several = (string) $command->answer('/project board');
        $command->answer('/project #' . $one->getId());
        $current = (string) $command->answer('/project');

        $this->assertStringContainsString('Several projects match "board"', $several);
        $this->assertStringContainsString('Board Two', $several);
        $this->assertStringContainsString('This chat is on **Board One**', $current);
        $this->assertStringContainsString('#' . $one->getId() . ' Board One', $current);
    }

    public function testOnlyTheCommandItselfIsACommand(): void
    {
        $agent = $this->factoryOrchestrator();
        $command = new ProjectChatCommand($agent, $this->conversationWith($agent), static::$cachedUser);

        $this->assertNull($command->answer('/projects'));
        $this->assertNull($command->answer('switch to /project budget'));
    }

    private function say(Agent $agent, Session $session, string $message): string
    {
        return new AgentChatKernel(
            agent: $agent,
            session: $session,
            message: $message,
            user: static::$cachedUser,
            persistConversation: false,
        )->execute();
    }

    private function factoryOrchestrator(): Agent
    {
        $agent = $this->makeAgent();
        $agent->type->update(['handler' => FactoryOrchestratorAgent::class]);

        return $agent->refresh();
    }

    private function projectFor(Agent $agent, string $title): Project
    {
        return new CreateProjectAction(
            ProjectData::from(
                $agent->app,
                static::$cachedUser,
                $agent->company,
                ['title' => $title, 'agent_id' => $agent->getId()]
            ),
        )->execute();
    }

    private function exists(Agent $agent, string $title): bool
    {
        return Project::query()->managedBy($agent)->where('title', $title)->exists();
    }

    private function conversationWith(Agent $agent): Session
    {
        return Session::create([
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'agents_id' => $agent->getId(),
            'uuid' => 'factory-chat-' . fake()->unique()->lexify('??????????'),
            'entity_namespace' => Users::class,
            'entity_id' => static::$cachedUser->getId(),
            'user' => ['id' => static::$cachedUser->getId()],
            'content' => [],
        ]);
    }
}
