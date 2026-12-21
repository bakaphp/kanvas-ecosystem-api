<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Services\FactoryServeClient;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\StartFactoryStageAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryBillingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryChangeKindEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryUploadPlatformEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PointArgentAtProjectAppJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\AnswerHarnessCodingPermissionTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\SetAppBillingTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartAppKickoffTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryFixTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryPullRequestTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryReleaseTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryTicketTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryUploadTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\UpdateNervousSystemPlanTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\UpdateNervousSystemTaskStatusTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForTaskJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Support\ConversationProject;
use Kanvas\Users\Models\Users;
use Override;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\MakesFactoryProjects;
use Tests\Traits\MakesPlans;
use Tests\Traits\SwitchesAppSetting;

/**
 * The factory's stages written in code. An orchestrator typing its own tasks leaves out the `Repo:`
 * lines, and the app work runs in the default checkout or not at all.
 */
final class FactoryStageTest extends TestCase
{
    use DatabaseTransactions;
    use MakesFactoryProjects;
    use MakesPlans;
    use SwitchesAppSetting;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testAKickoffRunsBothStepsOnTheMacInOrder(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );

        $this->assertTrue($result['success'], json_encode($result));
        [$create, $configure] = $this->stepsOf((int) $result['plan_id']);

        $this->assertSame([1, 2], [(int) $create->sequence, (int) $configure->sequence]);
        $this->assertTrue($create->agent?->is($builder) && $configure->agent?->is($builder));
        $this->assertSame(FactoryProjectSettingEnum::DEFAULT_TEMPLATE, TaskDirectives::repo($create->fullText()));
        $this->assertStringContainsString('New app: example-app', (string) $create->description);
        $this->assertSame('example-app', TaskDirectives::repo($configure->fullText()));
        $this->assertSame('kickoff/setup', TaskDirectives::branch($configure->fullText()));
        $this->assertStringContainsString('--bundle com.example.app', (string) $configure->description);
        Queue::assertPushed(WakeAgentForTaskJob::class, 2);
    }

    /** Designed ticket by ticket from ticket text alone, the app kept the template's look and no ticket had a whole-app design to match. */
    public function testAKickoffGivenTheBriefAndPlanDesignsEveryTicketsScreens(): void
    {
        Queue::fake();
        [$project, $builder, $designer] = $this->factoryProject();

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
            brief_url: 'https://files.example.com/business-brief.md',
            plan_url: 'https://files.example.com/technical-plan.md',
            design_files: "https://files.example.com/home.png\n\n https://files.example.com/brand.png ",
        );

        $this->assertTrue($result['success'], json_encode($result));
        [, $configure, $design] = $this->stepsOf((int) $result['plan_id']);

        $this->assertTrue($configure->agent?->is($builder));
        $this->assertTrue($design->agent?->is($designer));
        $this->assertSame('example-app', TaskDirectives::repo($design->fullText()));
        $this->assertSame('kickoff/design', TaskDirectives::branch($design->fullText()));

        $text = (string) $design->description;
        $this->assertStringContainsString('The approved technical plan, the contract: https://files.example.com/technical-plan.md', $text);
        $this->assertStringContainsString('https://files.example.com/business-brief.md', $text);
        $this->assertStringContainsString("  - https://files.example.com/home.png\n  - https://files.example.com/brand.png", $text);
        // A mockup that shows what no ticket builds, or data no ticket loads, cannot be matched by the build.
        $this->assertStringContainsString('Design exactly the screens the plan\'s tickets build, and nothing else', $text);
        $this->assertStringContainsString('never a value the ticket cannot load', $text);
        $this->assertStringContainsString('`## Ticket <number>: <short name>`', $text);
        $this->assertStringContainsString('git push origin HEAD:factory/integration', $text);
    }

    /** An app starts without choosing how it sells; work that needs a purchase waits for the person's choice. */
    public function testAnAppStartsWithoutBillingAndItsLogicWaitsForTheChoice(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject(billing: null);

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
            monetization_url: 'https://files.example.com/monetization-plan.md',
        );

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertNull(FactoryProjectSettingEnum::billingFor($project));
        [, $configure] = $this->stepsOf((int) $result['plan_id']);
        $text = (string) $configure->description;
        $this->assertStringContainsString(
            '`curl -fsSL \'https://files.example.com/monetization-plan.md\' -o specs/monetization.md`',
            $text
        );
        $this->assertStringNotContainsString('- Billing:', $text);
        $this->assertMatchesRegularExpression(
            '/^4\. Follow `specs\/workflows\/new-project-kickoff\.spec\.md`/m',
            $text
        );

        $ticket = $this->ticket()(
            project_id: $project->getId(),
            ticket_number: 1,
            short_name: 'paywall',
            ticket: 'As a user I want to subscribe.',
            environment: 'dev',
        );
        $this->assertTrue($ticket['success'], json_encode($ticket));
        [, $logic] = $this->stepsOf((int) $ticket['plan_id']);
        $this->assertStringContainsString(FactoryBillingEnum::notChosenBrief(), (string) $logic->description);
    }

    /**
     * Chosen halfway, the day the app starts charging, only as the person typed it, and never changed after:
     * what users bought lives in the store under the library that sold it.
     */
    public function testBillingIsSavedHalfwayOnlyAsThePersonChoseIt(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject(billing: null);

        $modelsOwnPick = $this->billing($this->chatWhereThePersonSaid('Add a paywall to the app'))(
            project_id: $project->getId(),
            billing: 'revenuecat',
        );
        $this->assertFalse($modelsOwnPick['success'], json_encode($modelsOwnPick));
        $this->assertNull(FactoryProjectSettingEnum::billingFor($project));

        $answered = $this->chatOf([
            ['user', 'Add a paywall to the app'],
            ['assistant', 'Kanvas IAP or RevenueCat? It cannot change later.'],
            ['user', 'RevenueCat'],
        ]);
        $saved = $this->billing($answered)(project_id: $project->getId(), billing: 'revenuecat');
        $this->assertTrue($saved['success'], json_encode($saved));
        $this->assertSame(FactoryBillingEnum::REVENUECAT, FactoryProjectSettingEnum::billingFor($project));

        $ticket = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 4,
            short_name: 'paywall',
            ticket: 'As a user I want to subscribe.',
            environment: 'dev',
        );
        [, $logic] = $this->stepsOf((int) $ticket['plan_id']);
        $this->assertStringContainsString('Never add expo-iap', (string) $logic->description);

        $changed = $this->billing($this->chatWhereThePersonSaid('Use Kanvas IAP instead'))(
            project_id: $project->getId(),
            billing: 'kanvas_iap',
        );
        $this->assertFalse($changed['success'], json_encode($changed));
        $this->assertStringContainsString('cannot change', (string) $changed['error']);
        $this->assertSame(FactoryBillingEnum::REVENUECAT, FactoryProjectSettingEnum::billingFor($project));
    }

    /** The design is only worth having if each ticket is built against its own part of it and checked against it. */
    public function testATicketIsBuiltAndCheckedAgainstItsOwnMockups(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $ticket = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 2,
            short_name: 'Home',
            ticket: 'As a user I see my items.',
            environment: 'dev',
        );
        [$design, $ship] = $this->stepsOf((int) $ticket['plan_id']);
        $section = 'the section `## Ticket 2:` in `specs/design/README.md`';

        $this->assertStringContainsString($section . ', that section is the design of this ticket', (string) $design->description);
        $this->assertStringContainsString('add nothing it does not show', (string) $design->description);
        // Screenshots of a signed-in screen need a login; without this the designer stopped to ask a person.
        $this->assertStringContainsString('{{secret:KANVAS_TEST_EMAIL}}', (string) $design->description);
        $this->assertStringContainsString('never ask a person for a login', (string) $design->description);
        $this->assertStringContainsString('wire each piece of data to the operation and field that section names', (string) $ship->description);
        $this->assertStringContainsString('the QA also compares each screen and state of this ticket', (string) $ship->description);

        $logicOnly = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 3,
            short_name: 'Records service',
            ticket: 'A service.',
            has_screens: false,
            environment: 'dev',
        );
        [$onlyStep] = $this->stepsOf((int) $logicOnly['plan_id']);
        $this->assertStringNotContainsString('specs/design/README.md', (string) $onlyStep->description);
    }

    public function testADesignWithoutThePlanStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
            brief_url: 'https://files.example.com/business-brief.md',
        );

        $this->assertStringContainsString('plan_url', (string) ($result['error'] ?? ''));
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testAKickoffWithoutTheBriefKeepsItsTwoSteps(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );

        $this->assertCount(2, $this->stepsOf((int) $result['plan_id']));
    }

    public function testABriefThatIsNotALinkStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
            brief_url: 'the brief on the research task',
            plan_url: 'https://files.example.com/technical-plan.md',
        );

        $this->assertStringContainsString('list_task_files', (string) ($result['error'] ?? ''));
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** A kickoff started again, after an interrupted run, must not create the app twice. */
    public function testStartingTheSameKickoffAgainReturnsTheOneOnTheBoard(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $kickoff = $this->kickoff();

        $first = $kickoff(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );
        $again = $kickoff(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );

        $this->assertTrue($again['reused']);
        $this->assertSame($first['plan_id'], $again['plan_id']);
        $this->assertSame(1, Plan::query()->where('project_id', $project->getId())->count());
        $this->assertStringContainsString('do not create them again', (string) $this->stepsOf((int) $first['plan_id'])[0]->description);
    }

    public function testATicketIsDesignedThenBuiltOnOneBranch(): void
    {
        Queue::fake();
        [$project, $builder, $designer] = $this->factoryProject();

        $result = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 3,
            short_name: 'Record list screen',
            ticket: "As a user I see my items.\nQuery: Repository: kanvas-ecosystem-api serves `files`.",
            environment: 'dev',
        );

        [$design, $ship] = $this->stepsOf((int) $result['plan_id']);

        $this->assertTrue($design->agent?->is($designer));
        $this->assertTrue($ship->agent?->is($builder));

        foreach ([$design, $ship] as $step) {
            // The ticket's own "Repository:" must not contradict the task's line and block it.
            $this->assertSame('example-app', TaskDirectives::repo($step->fullText()));
            $this->assertSame('ticket/3-record-list-screen', TaskDirectives::branch($step->fullText()));
        }

        // The designer and the builder work in folders of their own, so the design travels on the ticket branch.
        $this->assertStringContainsString(
            'git push origin HEAD:ticket/3-record-list-screen',
            (string) $design->description
        );
        $this->assertFalse(FactoryStage::landsOnIntegration((string) $design->description));
        $this->assertStringContainsString('git merge origin/ticket/3-record-list-screen', (string) $ship->description);
        // Given a whole ticket, the designer wrote its queries, config and agent ids too.
        $this->assertStringContainsString('You own the look and nothing else', (string) $design->description);
        $this->assertStringNotContainsString('You own the look and nothing else', (string) $ship->description);
        // Both steps start from where earlier tickets landed, and the ticket lands there with no one to wait for.
        $this->assertStringContainsString('merge it into this branch', (string) $design->description);
        $this->assertStringContainsString('git push origin HEAD:factory/integration', (string) $ship->description);
        $this->assertTrue(FactoryStage::landsOnIntegration((string) $ship->description));
        $this->assertStringContainsString('never open a pull request', (string) $ship->description);
        // A backend gap lands the work and is listed, instead of stopping a line nobody is watching.
        // A ticket whose feature does not work against Kanvas yet is blocked on the board, never done.
        $this->assertStringContainsString('Start your reply with "BLOCKED — waiting on backend"', (string) $ship->description);
        // The app's mandatory Argent QA run is skipped when the task does not name it.
        $this->assertStringContainsString('specs/qa/app-test.runbook.md', (string) $ship->description);
        // A ticket must not be reported done while a simulator cannot run it.
        $this->assertStringContainsString('BOTH the iOS simulator and the Android emulator', (string) $ship->description);
        $this->assertStringContainsString('reply BLOCKED', (string) $ship->description);
        // App data comes from Kanvas (messages, custom fields), never a new table or dummy data.
        $this->assertStringContainsString('Kanvas message with its own message type', (string) $ship->description);
        $this->assertStringNotContainsString('app-test.runbook', (string) $design->description);
    }

    /** Told only that the last ticket finished, the orchestrator reported it and never opened the release. */
    public function testAFinishedTicketTellsTheOrchestratorWhatToStartNext(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $result = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 2,
            short_name: 'Record list',
            ticket: 'As a user I see my records.',
            has_screens: false,
            environment: 'dev',
        );
        [$ship] = $this->stepsOf((int) $result['plan_id']);

        new UpdateTaskStatusAction($ship, TaskStatusEnum::DONE)->execute();

        Queue::assertPushed(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && str_contains((string) $job->triggerMessage, 'start_factory_release')
        );
    }

    /** The same ticket under another short name ("login screen" / "login-screen") is the one already on the board. */
    public function testTheSameTicketUnderAnotherNameReturnsTheOneOnTheBoard(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $first = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 3,
            short_name: 'login screen',
            ticket: 'As a user I keep questions.',
            environment: 'dev',
        );
        $again = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 3,
            short_name: 'login-screen',
            ticket: 'As a user I keep questions.',
            environment: 'dev',
        );
        $other = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 4,
            short_name: 'login-screen',
            ticket: 'Another ticket.',
            environment: 'dev',
        );

        $this->assertTrue($again['reused']);
        $this->assertSame($first['plan_id'], $again['plan_id']);
        $this->assertFalse($other['reused']);
    }

    /** An improvement numbered 1 sent the designer to the mockups of the app's first ticket, the timeline. */
    public function testANewTicketCannotTakeANumberTheAppAlreadyUsed(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        [$otherBoard] = $this->factoryProject();

        $first = $this->ticket()(
            project_id: $otherBoard->getId(),
            repository: 'example-app',
            ticket_number: 1,
            short_name: 'timeline',
            ticket: 'As a user I see my timeline.',
            environment: 'dev',
        );
        Plan::query()->findOrFail((int) $first['plan_id'])->update(['status' => 'done']);

        $clash = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 1,
            short_name: 'record opinions',
            ticket: 'As a user I get five opinions on my record values.',
            environment: 'dev',
        );
        $next = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 2,
            short_name: 'record opinions',
            ticket: 'As a user I get five opinions on my record values.',
            environment: 'dev',
        );

        $this->assertFalse($clash['success']);
        $this->assertStringContainsString(
            'Ticket 1 of example-app is already "Ticket 1: timeline',
            (string) $clash['error']
        );
        $this->assertStringContainsString('takes the next free number: 2', (string) $clash['error']);
        $this->assertTrue($next['success']);
    }

    /** A release PR means every ticket is done and the board is clean; one went ready with blocked tickets. */
    public function testAReleaseDoesNotStartWhileATicketIsNotDone(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $ticket = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 2,
            short_name: 'Record list',
            ticket: 'As a user I see my records.',
            has_screens: false,
            environment: 'dev',
        );
        [$ship] = $this->stepsOf((int) $ticket['plan_id']);
        new UpdateTaskStatusAction($ship, TaskStatusEnum::BLOCKED, blockedReason: 'waiting on backend')->execute();
        $user = static::$cachedUser;
        $release = new StartFactoryReleaseTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );

        $refused = $release(
            project_id: $project->getId(),
            repository: 'example-app',
            environment: 'dev',
        );

        $this->assertFalse($refused['success']);
        $this->assertStringContainsString('#' . $ship->getId(), json_encode($refused));
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->where('title', 'like', 'Release:%')->count());

        new UpdateTaskStatusAction($ship->refresh(), TaskStatusEnum::DONE)->execute();

        $this->assertTrue($release(
            project_id: $project->getId(),
            repository: 'example-app',
            environment: 'dev',
        )['success']);
    }

    /** Asked to "make a PR", the release tested the whole app with Argent: the person asks once it is tested. */
    public function testAPullRequestThePersonAskedForIsOpenedWithoutTestingTheApp(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();
        $ticket = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 2,
            short_name: 'Record list',
            ticket: 'As a user I see my records.',
            has_screens: false,
            environment: 'dev',
        );
        [$ship] = $this->stepsOf((int) $ticket['plan_id']);
        new UpdateTaskStatusAction($ship, TaskStatusEnum::BLOCKED, blockedReason: 'waiting on backend')->execute();
        $user = static::$cachedUser;
        $pullRequest = new StartFactoryPullRequestTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );

        $result = $pullRequest(project_id: $project->getId(), repository: 'example-app');
        $again = $pullRequest(project_id: $project->getId());

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertArrayNotHasKey('environment', $result);
        $this->assertTrue($again['reused']);
        $plan = Plan::query()->findOrFail((int) $result['plan_id']);
        $this->assertStringStartsWith('Pull request: example-app into develop', $plan->title);
        [$step] = $this->stepsOf($plan->getId());
        $this->assertSame($builder->getId(), (int) $step->agent_id);
        $text = (string) $step->description;
        $this->assertStringContainsString("Repo: example-app\nBranch: factory/integration", $text);
        $this->assertStringContainsString('do not run, build or test the app (no Argent', $text);
        $this->assertStringContainsString('from the commits the pull request carries', $text);
        $this->assertStringContainsString('git log --no-merges origin/develop..HEAD', $text);
        $this->assertStringContainsString('gh pr create --base develop --head factory/integration', $text);
        // The changelog push is not a landing: that would wake the orchestrator to start the next ticket.
        $this->assertStringContainsString('`git push origin factory/integration`', $text);
        $this->assertFalse(FactoryStage::landsOnIntegration($text));
        $this->assertStringNotContainsString('Environment:', $text);
        $this->assertStringNotContainsString('runbook', $text);
    }

    /** Cancelling a plan closes it: its blocked tasks stayed blocked and kept every later release refused. */
    public function testACancelledPlanDoesNotHoldTheReleaseBack(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $ticket = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 2,
            short_name: 'Record list',
            ticket: 'As a user I see my records.',
            has_screens: false,
            environment: 'dev',
        );
        [$ship] = $this->stepsOf((int) $ticket['plan_id']);
        new UpdateTaskStatusAction($ship, TaskStatusEnum::BLOCKED, blockedReason: 'dropped')->execute();
        Plan::query()->whereKey((int) $ticket['plan_id'])->update(['status' => PlanStatusEnum::CANCELLED->value]);
        $user = static::$cachedUser;

        $started = new StartFactoryReleaseTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        )(
            project_id: $project->getId(),
            repository: 'example-app',
            environment: 'dev',
        );

        $this->assertTrue($started['success'], json_encode($started));
    }

    /** The stage's one pull request, from the integration branch itself, after the unified app was tested. */
    public function testAReleaseOpensTheOnePullRequestIntoDevelop(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();
        $user = static::$cachedUser;
        $release = new StartFactoryReleaseTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );

        $result = $release(
            project_id: $project->getId(),
            repository: 'example-app',
            environment: 'dev',
        );
        $again = $release(
            project_id: $project->getId(),
            repository: 'example-app',
            environment: 'dev',
        );
        Carbon::setTestNow(now()->addDay());
        $nextDay = $release(
            project_id: $project->getId(),
            repository: 'example-app',
            environment: 'dev',
        );
        Carbon::setTestNow();

        // A release sent back and started again on another day is the same release, not a second one.
        $this->assertSame($result['plan_id'], $nextDay['plan_id']);

        $steps = $this->stepsOf((int) $result['plan_id']);
        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($builder));
        $this->assertSame('example-app', TaskDirectives::repo($steps[0]->fullText()));
        $text = (string) $steps[0]->description;
        $this->assertSame('factory/integration', TaskDirectives::branch($steps[0]->fullText()));
        $this->assertStringContainsString('git merge origin/factory/integration', $text);
        $this->assertStringNotContainsString('reset --hard', $text, 'work not pushed yet is never thrown away');
        // Nothing a ticket did may be lost when they are unified, and the whole app is tested before the PR.
        $this->assertStringContainsString('git merge-base --is-ancestor', $text);
        $this->assertStringContainsString('do not overlap or break each other', $text);
        $this->assertStringContainsString('BOTH the iOS simulator and the Android emulator', $text);
        // A release QA run by hand, or behind a login bypass, opened the pull request anyway.
        $this->assertStringContainsString('runs through Argent itself', $text);
        $this->assertStringContainsString('{{secret:KANVAS_TEST_EMAIL}}', $text);
        $this->assertStringNotContainsString('run the same checks by hand', $text);
        $this->assertStringContainsString('Only when that Argent QA passed', $text);
        // Argent is the gate: what it finds is fixed and re-checked before anything ships.
        $this->assertStringContainsString('Argent is also the gate', $text);
        $this->assertStringContainsString('repeat until it reports nothing', $text);
        // A release went ready with findings it had labelled minor, polish and pre-existing.
        $this->assertStringContainsString('minor, polish or pre-existing is fixed too', $text);
        $this->assertStringContainsString('overrides any manual fallback', $text);
        $this->assertLessThan(strpos($text, 'open the pull request from it'), strpos($text, 'full app sweep'));
        $this->assertStringContainsString('changelog entry dated ' . now()->toDateString(), $text);
        // A release PR went ready while records could be saved but never listed back.
        $this->assertStringContainsString('every ticket\'s feature works end to end against the Kanvas', $text);
        $this->assertStringContainsString('do not open a pull request or mark one ready', $text);
        $this->assertStringNotContainsString('"Waiting on backend" heading', $text);
        $this->assertTrue($again['reused']);
    }

    /** A factory task sent back to pending must run again: a plan wake alone is ignored by a factory agent. */
    public function testAFactoryTaskSentBackToPendingRunsAgain(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );
        [$create] = $this->stepsOf((int) $result['plan_id']);
        $user = static::$cachedUser;
        $status = new UpdateNervousSystemTaskStatusTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);

        $status($create->getId(), 'blocked', blocked_reason: 'The run was interrupted.');
        $status($create->getId(), 'pending', description: "Repo: example-template\nNew app: example-app\nAdd it to apps.txt.");

        Queue::assertPushed(
            WakeAgentForTaskJob::class,
            fn (WakeAgentForTaskJob $job): bool => $job->task->is($create),
        );
        $this->assertSame(2, Queue::pushed(WakeAgentForTaskJob::class, fn (WakeAgentForTaskJob $job): bool => $job->task->is($create))->count());
        Queue::assertNotPushed(
            WakeAgentForPlanJob::class,
            fn (WakeAgentForPlanJob $job): bool => $job->reason === WakeAgentForPlanJob::REASON_TASK_REOPENED,
        );
    }

    /**
     * A plan left blocked after its task was sent back gets no still-working updates, and the wake that
     * reports a finished stage skips a blocked plan.
     */
    public function testSendingTheBlockedWorkBackUnblocksThePlanUnlessAnotherStepIsStillBlocked(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );
        $plan = Plan::query()->findOrFail($result['plan_id']);
        [$create, $configure] = $this->stepsOf($plan->getId());
        $user = static::$cachedUser;
        $status = new UpdateNervousSystemTaskStatusTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);

        $status($create->getId(), 'blocked', blocked_reason: 'The run was interrupted.');
        $status($configure->getId(), 'blocked', blocked_reason: 'Waiting on step 1.');
        $plan->update(['status' => 'blocked']);

        $status($create->getId(), 'pending');
        $this->assertSame('blocked', $plan->refresh()->status, 'step 2 is still blocked');

        $status($configure->getId(), 'pending');
        $this->assertSame('active', $plan->refresh()->status);
    }

    /** A question a step asked belongs to that step: left blocked, it does not hold the plan back. */
    public function testABlockedQuestionDoesNotKeepThePlanBlockedOnceItsStepIsSentBack(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );
        $plan = Plan::query()->findOrFail($result['plan_id']);
        [$create] = $this->stepsOf($plan->getId());
        $user = static::$cachedUser;
        $status = new UpdateNervousSystemTaskStatusTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);

        $question = $this->makeTask($plan, TaskStatusEnum::BLOCKED, blockedReason: 'Nobody answered.');
        $question->parent_task_id = $create->getId();
        $question->saveOrFail();
        $status($create->getId(), 'blocked', blocked_reason: 'The run was interrupted.');
        $plan->update(['status' => 'blocked']);

        $status($create->getId(), 'pending');

        $this->assertSame('active', $plan->refresh()->status);
    }

    /** Only factory work: any other plan keeps the status its agents gave it. */
    public function testReopeningATaskOutsideTheFactoryLeavesItsPlanBlocked(): void
    {
        Queue::fake();
        $plan = $this->makePlan(['status' => 'blocked']);
        $task = $this->makeTask($plan, TaskStatusEnum::BLOCKED);
        $task->agent_id = $plan->agent_id;
        $task->saveOrFail();
        $user = static::$cachedUser;

        new UpdateNervousSystemTaskStatusTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user)(
            $task->getId(),
            'pending',
        );

        $this->assertSame('blocked', $plan->refresh()->status);
    }

    /** A company without a factory Mac keeps its project manager's toolset exactly as it was. */
    public function testOnlyACompanyWithAFactoryGivesItsProjectManagerTheStageTools(): void
    {
        $pm = $this->makeAgent();
        $pm->type->update(['handler' => ProjectManagerAgent::class]);

        $this->assertNotContains('start_app_kickoff', $this->toolNamesOf($pm->refresh()));
        $this->assertNotContains('answer_self_hosted_coding_permission', $this->toolNamesOf($pm));
        $this->assertStringNotContainsString('CODE IS THE FACTORY\'S WORK', $this->instructionsOf($pm));

        $this->factoryAgent();

        $tools = $this->toolNamesOf($pm);
        $this->assertContains('start_app_kickoff', $tools);
        $this->assertContains('start_factory_ticket', $tools);
        $this->assertContains('start_factory_fix', $tools);
        $this->assertContains('start_factory_release', $tools);
        // "Code it" goes to the builder; looking for a coding tool told the person the app could not change.
        $this->assertStringContainsString('CODE IS THE FACTORY\'S WORK', $this->instructionsOf($pm));
        $this->assertContains('answer_self_hosted_coding_permission', $tools);
        $this->assertContains('answer_self_hosted_coding_question', $tools);
    }

    /** A PM that read a pending ask as "blocked" marked a live run blocked, and the plan above it followed. */
    public function testATaskWhoseRunIsStillGoingKeepsItsStatus(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );
        [$create] = $this->stepsOf((int) $result['plan_id']);

        // The factory run is a sub-task of the step; the step waits on it.
        $runTask = $this->makeTask($create->plan, TaskStatusEnum::IN_PROGRESS);
        $runTask->parent_task_id = $create->getId();
        $runTask->saveOrFail();

        $run = new AgentTaskSession();
        $run->apps_id = $create->apps_id;
        $run->companies_id = $create->companies_id;
        $run->agent_id = $create->agent_id;
        $run->plan_id = $create->plan_id;
        $run->task_id = $runTask->getId();
        $run->harness = HarnessEnum::OPENCODE->value;
        $run->status = HarnessStatusEnum::AWAITING_PERMISSION->value;
        $run->saveOrFail();

        $user = static::$cachedUser;
        $status = new UpdateNervousSystemTaskStatusTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);

        foreach ([$runTask, $create] as $task) {
            $before = $task->refresh()->status;

            $answer = $status($task->getId(), 'blocked', blocked_reason: 'Waiting on a permission.');

            $this->assertStringContainsString('still going', (string) ($answer['error'] ?? ''));
            $this->assertSame($before, $task->refresh()->status);
        }

        $this->assertStringContainsString('still going', (string) ($status($create->getId(), 'pending')['error'] ?? ''));

        // Closing the whole plan would close the step with it.
        $plan = new UpdateNervousSystemPlanTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);
        $planBefore = $create->plan->refresh()->status;

        $this->assertStringContainsString('still going', (string) ($plan($create->plan_id, status: 'done')['error'] ?? ''));
        $this->assertSame($planBefore, $create->plan->refresh()->status);
        $this->assertNotSame('done', $create->refresh()->status);
    }

    /** The orchestrator passes on a person's decision about a teammate's run; it never makes one. */
    public function testTheOrchestratorOnlyRelaysAPermission(): void
    {
        $tool = new AnswerHarnessCodingPermissionTool($this->makeAgent(), onlyRelays: true);

        $result = $tool(job_id: 1, permission_id: 'per_1', decision: 'once');

        $this->assertFalse($result['success']);
        $this->assertSame('denied', $result['outcome']);
    }

    /** The orchestrator's turn runs on a queue worker, where nobody is logged in. */
    public function testTheBuilderResolvesWithNobodyLoggedIn(): void
    {
        [$project, $builder] = $this->factoryProject();
        Auth::forgetUser();

        $this->assertTrue(FactoryProjectSettingEnum::builderFor($project->refresh())?->is($builder));
    }

    /** A ticket with nothing on screen has no design step to run. */
    public function testATicketWithNothingOnScreenGoesStraightToTheBuilder(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();

        $result = $this->ticket()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 1,
            short_name: 'domain contracts',
            ticket: 'Define the typed interfaces for the app\'s items.',
            has_screens: false,
            environment: 'dev',
        );

        $steps = $this->stepsOf((int) $result['plan_id']);

        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($builder));
        $this->assertSame('ticket/1-domain-contracts', TaskDirectives::branch($steps[0]->fullText()));
        $this->assertStringNotContainsString('screenshots', (string) $steps[0]->description);
    }

    /**
     * Each app gets a project of its own, made by the orchestrator, so a project nobody set up builds with
     * the company's factory agents.
     */
    #[Group('serial')]
    public function testANewAppProjectBuildsWithTheCompanysFactoryAgents(): void
    {
        [, $builder, $designer] = $this->factoryProject();
        $project = new CreateProjectAction(
            ProjectData::from(
                app(Apps::class),
                static::$cachedUser,
                static::$cachedUser->getCurrentCompany(),
                ['title' => 'Example App', 'agent_id' => $this->orchestrator->getId()],
            ),
        )->execute();
        $company = $project->company;

        $resolves = function () use ($project, $builder, $designer): void {
            $this->assertTrue(FactoryProjectSettingEnum::builderFor($project)?->is($builder));
            $this->assertTrue(FactoryProjectSettingEnum::designerFor($project)?->is($designer));
            $this->assertSame(
                FactoryProjectSettingEnum::DEFAULT_TEMPLATE,
                FactoryProjectSettingEnum::templateFor($project)
            );
        };

        $this->withSetting(
            $company,
            FactoryProjectSettingEnum::BUILDER_AGENT->value,
            $builder->getId(),
            fn () => $this->withSetting(
                $company,
                FactoryProjectSettingEnum::DESIGNER_AGENT->value,
                $designer->getId(),
                $resolves
            )
        );
    }

    #[Group('serial')]
    public function testAProjectsOwnFactoryAgentsWinOverTheCompanys(): void
    {
        [$project, $builder] = $this->factoryProject();
        $other = $this->factoryAgent();

        $this->withSetting(
            $project->company,
            FactoryProjectSettingEnum::BUILDER_AGENT->value,
            $other->getId(),
            fn () => $this->assertTrue(FactoryProjectSettingEnum::builderFor($project)?->is($builder))
        );
    }

    #[Group('serial')]
    public function testAProjectSetToNoBuilderDoesNotTakeTheCompanys(): void
    {
        [$project] = $this->factoryProject();
        $project->set(FactoryProjectSettingEnum::BUILDER_AGENT->value, 0);

        $this->withSetting(
            $project->company,
            FactoryProjectSettingEnum::BUILDER_AGENT->value,
            $this->factoryAgent()->getId(),
            fn () => $this->assertNull(FactoryProjectSettingEnum::builderFor($project))
        );
    }

    /**
     * "Run the app" dead-ended in capability_lookup: nothing in Kanvas reaches the Mac except a builder step.
     */
    public function testRunningAnAppIsOneBuilderStepThatChangesNothing(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();

        $result = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Run the app on iOS and Android',
            environment: 'production',
        );

        $steps = $this->stepsOf((int) $result['plan_id']);
        $text = $steps[0]->fullText();

        $this->assertTrue($result['success']);
        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($builder));
        $this->assertSame('example-app', TaskDirectives::repo($text));
        $this->assertSame(FactoryStage::INTEGRATION_BRANCH, TaskDirectives::branch($text), 'the app\'s working branch');
        $this->assertStringContainsString('Run the app on iOS and Android', $text);
        $this->assertStringContainsString('.kanvas/device app --env prod', $text);
        $this->assertStringContainsString('Environment: prod (production Kanvas: real data. Look and read only', $text);
        $this->assertSame('prod', $result['environment']);
        $this->assertStringContainsString('origin/' . FactoryStage::INTEGRATION_BRANCH, $text, 'the newest work runs');
        $this->assertStringContainsString('Change no code, commit nothing, push nothing', $text);
        $this->assertStringContainsString('A command they asked for on the checkout is yours to run', $text);
        $this->assertStringContainsString('`yarn install --frozen-lockfile`, `pod install` in `ios/`', $text);
        $this->assertStringContainsString('put it back with `git checkout -- <file>`', $text);
        $this->assertFalse(FactoryStage::landsOnIntegration($text), 'nothing lands, so no next ticket is started');
        // One login for every environment typed the dev account into prod until the retries locked it.
        $this->assertStringContainsString('`Environment: prod` `{{secret:KANVAS_PROD_TEST_EMAIL}}`', $text);
        $this->assertStringContainsString('never another environment\'s login', $text);
        $this->assertStringContainsString('rejected once, stop signing in and reply BLOCKED', $text);
    }

    /** "Code it" about something no ticket covers: the builder changes it on its own branch and lands it. */
    public function testAChangeNoTicketCoversIsOneBuilderStepThatLands(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'Reader agent id',
            request: 'Use agent 1357 to read documents instead of 18365.',
            environment: 'dev',
        );

        $steps = $this->stepsOf((int) $result['plan_id']);
        $text = $steps[0]->fullText();

        $this->assertTrue($result['success']);
        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($builder));
        $this->assertSame('example-app', TaskDirectives::repo($text));
        $this->assertSame('fix/reader-agent-id', TaskDirectives::branch($text));
        $this->assertStringContainsString('Use agent 1357 to read documents instead of 18365.', $text);
        $this->assertStringContainsString('BOTH the iOS simulator and the Android emulator', $text);
        $this->assertStringContainsString('Never change kanvas-ecosystem-api yourself', $text);
        $this->assertTrue(FactoryStage::landsOnIntegration($text));
        $this->assertSame(
            FactoryChangeKindEnum::FIX,
            FactoryChangeKindEnum::fromTitle((string) Plan::find($result['plan_id'])?->title)
        );
    }

    /** A new look is the designer's alone: the builder, who does not design, redesigned the login screen. */
    public function testALookOnlyDesignChangeIsTheDesignersFromStartToFinish(): void
    {
        Queue::fake();
        [$project, , $designer] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'Redesign',
            repository: 'example-app',
            short_name: 'Login screen',
            request: 'Make a new design for the login screen.',
            environment: 'prod',
        );

        $steps = $this->stepsOf((int) $result['plan_id']);
        $text = $steps[0]->fullText();

        $this->assertTrue($result['success']);
        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($designer));
        $this->assertSame('design/login-screen', TaskDirectives::branch($text));
        $this->assertSame(FactoryEnvironmentEnum::PROD, FactoryEnvironmentEnum::inTaskText($text));
        $this->assertStringContainsString('Make a new design for the login screen.', $text);
        $this->assertStringContainsString('Decide, do not ask', $text);
        $this->assertStringContainsString('## Change: Login screen', $text);
        $this->assertStringContainsString('BOTH the iOS simulator and the Android emulator', $text);
        $this->assertStringContainsString('with your mockups: a difference is a finding', $text);
        $this->assertStringNotContainsString('is the builder\'s, not yours', $text);
        $this->assertTrue(FactoryStage::landsOnIntegration($text));
        $this->assertSame(
            FactoryChangeKindEnum::DESIGN,
            FactoryChangeKindEnum::fromTitle((string) Plan::find($result['plan_id'])?->title)
        );
    }

    public function testADesignThatNeedsLogicGetsOnlyItsLogicFromTheBuilder(): void
    {
        Queue::fake();
        [$project, $builder, $designer] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'design',
            needs_logic: true,
            repository: 'example-app',
            short_name: 'Login screen',
            request: 'Redesign the login screen and add sign in with a magic link.',
            environment: 'dev',
        );

        $steps = $this->stepsOf((int) $result['plan_id']);
        [$design, $logic] = [$steps[0]->fullText(), $steps[1]->fullText()];

        $this->assertCount(2, $steps);
        $this->assertTrue($steps[0]->agent?->is($designer));
        $this->assertTrue($steps[1]->agent?->is($builder));
        $this->assertSame('design/login-screen', TaskDirectives::branch($design));
        $this->assertSame('design/login-screen', TaskDirectives::branch($logic));
        $this->assertStringContainsString('is the builder\'s, not yours', $design);
        $this->assertStringContainsString('git push origin HEAD:design/login-screen', $design);
        $this->assertFalse(FactoryStage::landsOnIntegration($design));
        $this->assertStringContainsString('git merge origin/design/login-screen', $logic);
        $this->assertStringContainsString('you never design it yourself', $logic);
        $this->assertStringContainsString('You are not the designer', $logic);
        $this->assertStringContainsString('with the mockups: a difference is a finding', $logic);
        $this->assertTrue(FactoryStage::landsOnIntegration($logic));
    }

    public function testARefactorIsOneBuilderStepThatChangesNothingVisible(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'refactor',
            repository: 'example-app',
            short_name: 'Split documents hook',
            request: 'Split the documents hook into smaller hooks.',
            environment: 'dev',
        );

        $steps = $this->stepsOf((int) $result['plan_id']);
        $text = $steps[0]->fullText();

        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($builder));
        $this->assertSame('refactor/split-documents-hook', TaskDirectives::branch($text));
        $this->assertStringContainsString('Nothing a person sees or does may change', $text);
        $this->assertStringNotContainsString('Find the cause', $text);
        $this->assertTrue(FactoryStage::landsOnIntegration($text));
    }

    /** A feature sent as a change put the builder on its screens: a feature is a ticket, planned and designed first. */
    public function testANewFeatureIsNeverStartedAsAChange(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'feature',
            repository: 'example-app',
            short_name: 'Record value opinions',
            request: 'After adding a record, five agents give me their opinion of its values.',
            environment: 'dev',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('denied', $result['outcome']);
        $this->assertStringContainsString('Mobile Planning Agent', (string) $result['note']);
        $this->assertStringContainsString('start_factory_ticket', (string) $result['note']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** Which agent works a change depends on its kind, so the orchestrator must say it, not leave it to a default. */
    public function testANewChangeWithoutAKindStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            repository: 'example-app',
            short_name: 'Login screen',
            request: 'Make a new design for the login screen.',
            environment: 'dev',
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString(
            'kind must be one of fix, design or refactor',
            (string) $result['error']
        );
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testAnOpenDesignChangeIsListedBeforeAnotherChangeOpens(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $design = $this->fix()(
            project_id: $project->getId(),
            kind: 'design',
            repository: 'example-app',
            short_name: 'Login screen',
            request: 'Make a new design for the login screen.',
            environment: 'dev',
        );
        $again = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Login look',
            request: 'The login screen needs a new look.',
            environment: 'dev',
        );

        $this->assertSame([$design['plan_id']], array_column($again['open_changes'], 'plan_id'));
        $this->assertSame(['design'], array_column($again['open_changes'], 'kind'));
    }

    /** A person asking three times for one rename left three fixes on the board, two of them blocked. */
    public function testAFixAskedAgainIsListedInsteadOfOpenedTwice(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $first = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App display name',
            request: 'Change the name to Acme Notes.',
            environment: 'dev',
        );
        $again = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Complete Acme Notes rename',
            request: 'Change the name to something more appealing.',
            environment: 'dev',
        );

        $this->assertSame('noop', $again['outcome']);
        $this->assertSame([$first['plan_id']], array_column($again['open_changes'], 'plan_id'));
        $this->assertStringContainsString('continues_plan_id', (string) $again['note']);
        $this->assertSame(1, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testAFixAskedAgainWhileItRunsIsLeftAlone(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $first = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App display name',
            request: 'Change the name to Acme Notes.',
            environment: 'dev',
        );
        [$step] = $this->stepsOf((int) $first['plan_id']);
        $before = $step->description;

        $continued = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'App display name',
            request: 'Change the name, again.',
            environment: 'dev',
            continues_plan_id: (int) $first['plan_id'],
        );

        $this->assertSame('noop', $continued['outcome']);
        $this->assertStringContainsString('already being worked on', (string) $continued['note']);
        $this->assertSame($before, $step->refresh()->description);
        $this->assertSame(1, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testABlockedFixAskedAgainGoesBackToTheBuilderOnTheEnvironmentNamedNow(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $first = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App display name',
            request: 'Change the name to Acme Notes.',
            environment: 'dev',
        );
        [$step] = $this->stepsOf((int) $first['plan_id']);
        new UpdateTaskStatusAction(
            task: $step,
            newStatus: TaskStatusEnum::BLOCKED,
            blockedReason: 'The run stopped before it finished.',
        )->execute();

        $continued = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Acme Notes rename prod retry',
            request: 'Change the name, and check it on production.',
            environment: 'prod',
            continues_plan_id: (int) $first['plan_id'],
        );
        $text = $step->refresh()->fullText();

        $this->assertTrue($continued['success']);
        $this->assertTrue($continued['sent_back']);
        $this->assertSame(TaskStatusEnum::PENDING->value, $step->status);
        $this->assertStringContainsString(
            "The person asked again, in their words:\nChange the name, and check it",
            $text
        );
        $this->assertStringContainsString("\nEnvironment: prod", $text);
        $this->assertStringNotContainsString("\nEnvironment: dev", $text);
        $this->assertSame('fix/app-display-name', TaskDirectives::branch($text));
        $this->assertSame(1, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testADifferentChangeOpensItsOwnFix(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App display name',
            request: 'Change the name to Acme Notes.',
            environment: 'dev',
        );

        $other = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Upload limit',
            request: 'Allow 20 MB uploads.',
            environment: 'dev',
            new_change: true,
        );

        $this->assertTrue($other['success']);
        $this->assertFalse($other['reused']);
        $this->assertSame(2, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** Gemini fills a left-out integer with 0, which must read as no plan, never as plan 0. */
    public function testAZeroPlanIdIsNoPlanAndANewChangeStarts(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'Add EAS project id',
            request: 'Add the EAS project id 31574430-c176-4509-8f67-24ab8923872e.',
            environment: 'prod',
            continues_plan_id: 0,
            new_change: true,
        );

        $this->assertTrue($result['success']);
        $this->assertFalse($result['reused']);
        $this->assertSame(1, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testContinuingAPlanThatIsNotAnOpenFixStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App display name',
            request: 'Change the name.',
            environment: 'dev',
            continues_plan_id: 999999999,
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('is not an open change of this app', (string) $result['error']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** A fix is not a ticket of the plan, so finishing it must not move the orchestrator on to the next one. */
    public function testAFinishedFixStartsNoTicket(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'Reader agent id',
            request: 'Use agent 1357.',
            environment: 'dev',
        );
        [$step] = $this->stepsOf((int) $result['plan_id']);

        new UpdateTaskStatusAction($step, TaskStatusEnum::DONE)->execute();

        Queue::assertPushed(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && str_contains((string) $job->triggerMessage, 'This fix landed')
                && ! str_contains((string) $job->triggerMessage, 'start_factory_release')
        );
    }

    /** An upload asks dev or prod and the platform every time: the chat's earlier environment is no answer. */
    public function testAnUploadAsksDevOrProdAndThePlatformUntilThePersonAnswered(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $nothing = $this->upload($this->chatWhereThePersonSaid('Upload the app to EAS'))(
            project_id: $project->getId(),
            environment: 'prod',
            platform: 'ios',
            repository: 'example-app',
        );
        $longAgo = $this->upload($this->chatWhereThePersonSaid(
            'Run it on prod',
            'Looks good',
            'Thanks',
            'Upload the app to EAS',
            'ios'
        ))(
            project_id: $project->getId(),
            environment: 'prod',
            platform: 'ios',
            repository: 'example-app',
        );

        $this->assertFalse($nothing['success']);
        $this->assertStringContainsString('"Dev or prod? iOS, Android or both?"', (string) $nothing['note']);
        $this->assertFalse($longAgo['success']);
        $this->assertStringContainsString('"Dev or prod?"', (string) $longAgo['note']);
        $this->assertStringNotContainsString('both?"', (string) $longAgo['note']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testAnUploadRunsTheAppsOwnShipScriptForWhatThePersonAnswered(): void
    {
        Queue::fake();
        [$project, $builder] = $this->factoryProject();

        $result = $this->upload($this->chatWhereThePersonSaid('Upload the app to EAS', 'prod', 'ios'))(
            project_id: $project->getId(),
            environment: 'prod',
            platform: 'ios',
            repository: 'example-app',
        );
        $steps = $this->stepsOf((int) $result['plan_id']);
        $text = $steps[0]->fullText();

        $this->assertTrue($result['success']);
        $this->assertCount(1, $steps);
        $this->assertTrue($steps[0]->agent?->is($builder));
        $this->assertSame(FactoryStage::INTEGRATION_BRANCH, TaskDirectives::branch($text));
        $this->assertStringContainsString('`.kanvas/ship app prod --platform ios`', $text);
        $this->assertStringContainsString('`eas:ship:prod:ios`', $text);
        $this->assertStringContainsString('TestFlight', $text);
        $this->assertStringContainsString('Never run `eas` or `yarn eas:*` yourself', $text);
        $this->assertStringContainsString('Change no code', $text);
    }

    public function testBothPlatformsRunTheIosAndAndroidScripts(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->upload($this->chatWhereThePersonSaid('Upload it to EAS', 'dev, both'))(
            project_id: $project->getId(),
            environment: 'dev',
            platform: 'both',
            repository: 'example-app',
        );
        $text = $this->stepsOf((int) $result['plan_id'])[0]->fullText();

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('`.kanvas/ship app dev --platform all`', $text);
        $this->assertStringContainsString('`eas:ship:dev:ios` and `eas:ship:dev:android`', $text);
        $this->assertStringContainsString('TestFlight and the Play Store', $text);
    }

    /** The answers are the person's: a model that heard "dev" and "android" cannot ship prod iOS. */
    public function testAnUploadThatDisagreesWithThePersonsAnswersStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->upload($this->chatWhereThePersonSaid('Upload the app to EAS', 'dev', 'android'))(
            project_id: $project->getId(),
            environment: 'prod',
            platform: 'ios',
            repository: 'example-app',
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('environment dev and platform android', (string) $result['note']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testAnUploadWithNoChatStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->upload()(
            project_id: $project->getId(),
            environment: 'prod',
            platform: 'ios',
            repository: 'example-app',
        );

        $this->assertFalse($result['success']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** Words from before the orchestrator's last reply belong to an earlier exchange, not to this upload. */
    public function testAnUploadAsksAgainWhenItsWordsCameBeforeTheLastReply(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $chat = $this->chatOf([
            ['user', 'Fix the iOS crash on prod'],
            ['assistant', 'Started the fix on prod.'],
            ['user', 'Upload it'],
        ]);

        $result = $this->upload($chat)(project_id: $project->getId(), repository: 'example-app');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('"Dev or prod? iOS, Android or both?"', (string) $result['note']);
        $this->assertSame(0, $this->uploadsOf($project));
    }

    /** The question carries the request on to the answers: "the Play Store" is Android. */
    public function testAnUploadStartsOnTheAnswersToItsQuestion(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $chat = $this->chatOf([
            ['user', 'Upload the app to EAS'],
            ['assistant', 'Dev or prod? iOS, Android or both?'],
            ['user', 'prod, the Play Store only'],
        ]);

        $result = $this->upload($chat)(project_id: $project->getId(), repository: 'example-app');
        $text = $this->stepsOf((int) $result['plan_id'])[0]->fullText();

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('`.kanvas/ship app prod --platform android`', $text);
    }

    /** A blocker fixed on the Mac (a checkout SSH could not read) must not keep every later ask stopped. */
    public function testABlockedUploadAskedAgainGoesBackToTheBuilder(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $first = $this->upload($this->chatWhereThePersonSaid('Upload the app to EAS', 'prod', 'ios'))(
            project_id: $project->getId(),
            repository: 'example-app',
        );
        [$step] = $this->stepsOf((int) $first['plan_id']);
        new UpdateTaskStatusAction(
            task: $step,
            newStatus: TaskStatusEnum::BLOCKED,
            blockedReason: 'The factory machine has no checkout by that name.',
        )->execute();

        $again = $this->upload($this->chatOf([
            ['user', 'Now upload the app to EAS and the app store'],
            ['assistant', 'iOS, Android or both?'],
            ['user', 'ios'],
            ['assistant', 'Dev or prod?'],
            ['user', 'prod'],
        ]))(project_id: $project->getId());

        $this->assertTrue($again['success']);
        $this->assertTrue($again['sent_back']);
        $this->assertSame($first['plan_id'], $again['plan_id']);
        $this->assertSame(TaskStatusEnum::PENDING->value, $step->refresh()->status);
        $this->assertStringContainsString(
            "The person asked again, in their words:\nNow upload the app to EAS and the app store\nios\nprod",
            $step->fullText()
        );
        $this->assertSame(1, $this->uploadsOf($project));
    }

    public function testAnUploadAskedAgainWhileItRunsIsLeftAlone(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $ask = fn (): array => $this->upload($this->chatWhereThePersonSaid('Upload it to EAS', 'prod', 'ios'))(
            project_id: $project->getId(),
            repository: 'example-app',
        );
        $first = $ask();
        [$step] = $this->stepsOf((int) $first['plan_id']);
        $before = $step->fullText();

        $again = $ask();

        $this->assertTrue($again['reused']);
        $this->assertArrayNotHasKey('sent_back', $again);
        $this->assertSame($before, $step->refresh()->fullText());
        $this->assertSame(1, $this->uploadsOf($project));
    }

    /**
     * A wake runs on the plan's board, whose prompts are Kanvas's own: the person's words are read from the
     * conversation the plan was asked in, and a prompt quoting the questions answers nothing.
     */
    public function testAWakeReadsThePersonsChatNeverItsOwnPrompt(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $asked = $this->chatWhereThePersonSaid('Upload the app to EAS', 'dev', 'ios');
        $fix = $this->fix($asked)(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'Reader agent id',
            request: 'Use agent 1357.',
        );
        $prompt = 'The app is done. Ask the person "Dev or prod? iOS, Android or both?" and start it on prod.';
        $planBoard = $this->chatOf([['user', $prompt]], Plan::query()->findOrFail((int) $fix['plan_id']));
        $projectBoard = $this->chatOf([['user', $prompt]], $project);

        $fromThePlan = $this->upload($planBoard)(project_id: $project->getId(), repository: 'example-app');
        $fromTheProject = $this->upload($projectBoard)(project_id: $project->getId(), repository: 'example-app');

        $this->assertTrue($fromThePlan['success']);
        $this->assertStringContainsString(
            '`.kanvas/ship app dev --platform ios`',
            $this->stepsOf((int) $fromThePlan['plan_id'])[0]->fullText()
        );
        $this->assertFalse($fromTheProject['success']);
        $this->assertSame(1, $this->uploadsOf($project));
    }

    /** A finished release is a finished app: its iOS and Android upload starts by itself, on the release's Kanvas. */
    public function testAFinishedReleaseUploadsTheAppOnTheEnvironmentItRanOn(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $release = $this->startRelease($project, FactoryEnvironmentEnum::PROD);

        new UpdateTaskStatusAction($this->stepsOf($release->getId())[0], TaskStatusEnum::DONE)->execute();

        $upload = Plan::query()
            ->where('project_id', $project->getId())
            ->where('title', 'like', 'Upload: %')
            ->sole();
        $text = $this->stepsOf($upload->getId())[0]->fullText();

        $this->assertSame('Upload: prod iOS and Android (example-app)', $upload->title);
        $this->assertStringContainsString('`.kanvas/ship app prod --platform all`', $text);
        Queue::assertPushed(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => str_contains(
                (string) $job->triggerMessage,
                'its upload started by itself as plan ' . $upload->getId()
            )
        );
    }

    public function testABlockedReleaseUploadsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $release = $this->startRelease($project, FactoryEnvironmentEnum::PROD);

        new UpdateTaskStatusAction($this->stepsOf($release->getId())[0], TaskStatusEnum::BLOCKED)->execute();

        $this->assertSame(0, $this->uploadsOf($project));
    }

    /** Local Kanvas is a laptop's: nothing built against it goes to a store, so the person is asked instead. */
    public function testAReleaseOnLocalAsksBeforeAnyUpload(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $release = $this->startRelease($project, FactoryEnvironmentEnum::LOCAL);

        new UpdateTaskStatusAction($this->stepsOf($release->getId())[0], TaskStatusEnum::DONE)->execute();

        $this->assertSame(0, $this->uploadsOf($project));
        Queue::assertPushed(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => str_contains(
                (string) $job->triggerMessage,
                '"Dev or prod? iOS, Android or both?"'
            )
        );
    }

    /** A run starts with no memory of the app, so every step that works on it reads its rules first. */
    public function testEveryStepThatWorksOnTheAppReadsItsClaudeMdAndSpecsFirst(): void
    {
        [$project] = $this->factoryProject();
        $stages = [
            FactoryStage::ticket(
                $project,
                'example-app',
                1,
                'Login',
                'Build the login screen.'
            ),
            FactoryStage::change(
                $project,
                'example-app',
                'Reader agent id',
                'Use agent 1357.'
            ),
            FactoryStage::task(
                $project,
                'example-app',
                'Take screenshots of home.',
                FactoryEnvironmentEnum::DEV
            ),
            FactoryStage::upload(
                $project,
                'example-app',
                FactoryEnvironmentEnum::PROD,
                FactoryUploadPlatformEnum::IOS
            ),
        ];

        foreach ($stages as $stage) {
            foreach ($stage->steps as $step) {
                $this->assertStringContainsString(
                    'First read `CLAUDE.md`, `specs/README.md` and every spec that covers',
                    $step->instructions,
                    $step->title
                );
            }
        }
    }

    /** The model typing the folder name on every call is where a wrong checkout comes from. */
    public function testTheFirstStageTeachesTheProjectItsRepositoryAndLaterOnesNeedNone(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $first = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Run the app',
            environment: 'dev',
        );
        $later = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Reader agent id',
            request: 'Use agent 1357.',
            environment: 'dev',
        );
        $elsewhere = $this->task()(
            project_id: $project->getId(),
            repository: 'other-app',
            request: 'Run that one',
            environment: 'dev',
        );

        $this->assertTrue($first['success']);
        $this->assertTrue($later['success']);
        $this->assertSame('example-app', FactoryProjectSettingEnum::repositoryFor($project->refresh()));
        $this->assertSame('example-app', TaskDirectives::repo($this->stepsOf((int) $later['plan_id'])[0]->fullText()));
        $elsewhereText = $this->stepsOf((int) $elsewhere['plan_id'])[0]->fullText();
        $this->assertSame('other-app', TaskDirectives::repo($elsewhereText));
        $this->assertSame(
            'example-app',
            FactoryProjectSettingEnum::repositoryFor($project->refresh()),
            'the first one stays'
        );
    }

    /** "Run the app" names no backend: the person is asked, never a default the model picked. */
    public function testARunWithNoEnvironmentStartsNothingAndAsks(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $none = $this->task()(project_id: $project->getId(), repository: 'example-app', request: 'Run the app');
        $unknown = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Run the app',
            environment: 'staging',
        );

        foreach ([$none, $unknown] as $result) {
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('dev or prod?', (string) $result['note']);
        }
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** A stage QAs the app on the environment it was given, through the device script, never yarn. */
    public function testAStageTestsOnItsEnvironmentThroughTheDeviceScript(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $onDev = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'Reader agent id',
            request: 'Use agent 1357.',
            environment: 'dev',
        );
        $onLocal = $this->fix($this->chatWhereThePersonSaid('Allow 20 MB uploads and test it on localhost'))(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Upload limit',
            request: 'Allow 20 MB uploads.',
            environment: 'localhost',
            new_change: true,
        );

        $devText = $this->stepsOf((int) $onDev['plan_id'])[0]->fullText();
        $localText = $this->stepsOf((int) $onLocal['plan_id'])[0]->fullText();

        $this->assertStringContainsString("\nEnvironment: dev\n", $devText);
        $this->assertStringContainsString("\nEnvironment: local\n", $localText);
        $this->assertStringContainsString('`.kanvas/device app` and the environment on this task', $devText);
        $this->assertStringContainsString('never `yarn ios`', $devText);
    }

    /** A conversation about production stays on production: the run uses it with no argument, never dev. */
    public function testAStageRunsOnTheEnvironmentThePersonLastNamedInTheChat(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $chat = $this->chatWhereThePersonSaid(
            'Run the app on both platforms pointing to the production environment',
            'Now change the name to something more appealing',
            'You are running it on local again',
        );

        $leftOut = $this->fix($chat)(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App name',
            request: 'Change the name.',
        );
        $modelPickedDev = $this->fix($chat)(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'App name',
            request: 'Change the name.',
            environment: 'dev',
        );

        $this->assertTrue($leftOut['success']);
        $this->assertSame('prod', $leftOut['environment']);
        $this->assertStringContainsString(
            "\nEnvironment: prod",
            $this->stepsOf((int) $leftOut['plan_id'])[0]->fullText()
        );
        $this->assertFalse($modelPickedDev['success']);
        $this->assertStringContainsString('last said prod', (string) $modelPickedDev['error']);
        $this->assertSame(1, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** The person's newest word wins, and a file name or a chat that never named one decides nothing. */
    public function testTheNewestEnvironmentThePersonNamedWinsAndNoneMeansAsk(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $backOnDev = $this->chatWhereThePersonSaid('Test it on production', 'Ok, this time use dev');
        $neverNamed = $this->chatWhereThePersonSaid('Change the name', 'The .env.prod file is fine');

        $onDev = $this->fix($backOnDev)(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'App name',
            request: 'Change the name.',
        );
        $asked = $this->fix($neverNamed)(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'App name',
            request: 'Change the name.',
        );
        $guessed = $this->ticket($neverNamed)(
            project_id: $project->getId(),
            ticket_number: 1,
            short_name: 'Home',
            ticket: 'As a user I see my items.',
            environment: 'prod',
        );

        $this->assertSame('dev', $onDev['environment']);
        foreach ([$asked, $guessed] as $result) {
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('dev or prod?', (string) $result['note']);
        }
    }

    /**
     * Local is the person's word, read off what they typed, never the model's argument: a model that picks it
     * puts the app on a laptop's Kanvas. A file name is not asking for it.
     */
    public function testLocalIsRefusedUnlessThePersonSaidIt(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $noChat = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Run the app',
            environment: 'local',
        );
        $fileNameOnly = $this->task($this->chatWhereThePersonSaid('Run the app, the .env.local is wrong'))(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Run the app',
            environment: 'local',
        );
        $fixOnLocal = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: 'Upload limit',
            request: 'Allow 20 MB uploads.',
            environment: 'local',
        );

        foreach ([$noChat, $fileNameOnly, $fixOnLocal] as $result) {
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('only when the person says "local"', (string) $result['error']);
        }
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());

        $asked = $this->task($this->chatWhereThePersonSaid('Run the app on local'))(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Run the app',
            environment: 'local',
        );

        $this->assertTrue($asked['success']);
        $this->assertSame('local', $asked['environment']);
    }

    /** Argent types the test login of the app it started from, so it follows the app the chat switched to. */
    public function testSwitchingTheChatToAnAppProjectPointsArgentAtThatApp(): void
    {
        Queue::fake();
        [$app] = $this->factoryProject();
        [$noApp] = $this->factoryProject();
        $app->set(FactoryProjectSettingEnum::APP_REPO->value, 'example-app');
        $chat = $this->chatWhereThePersonSaid('/project Example App');

        ConversationProject::focus($chat, $app);
        ConversationProject::focus($chat, $noApp);

        Queue::assertPushed(PointArgentAtProjectAppJob::class, 1);
        Queue::assertPushed(
            PointArgentAtProjectAppJob::class,
            fn (PointArgentAtProjectAppJob $job): bool => $job->project->getId() === $app->getId()
        );
    }

    public function testArgentIsPointedAtTheProjectAppOnItsBuildersMachine(): void
    {
        [$project, $builder] = $this->factoryProject();
        $project->set(FactoryProjectSettingEnum::APP_REPO->value, 'example-app');
        $builder->set(AgentCustomFieldEnum::MACHINE_ID->value, $this->factoryMachine()->getId());
        $factory = $this->scriptedFactory('{"repo":"example-app","argent":"/Users/x/example-app","pid":"1"}');

        new PointArgentAtProjectAppJob($project)->handle();

        $this->assertCount(1, $factory->commands);
        $this->assertStringContainsString("'argent' 'example-app'", $factory->commands[0]);
    }

    /** A run testing the app Argent serves keeps it: the job gives up quietly and the chat is not failed. */
    public function testArgentInUseByARunIsLeftWhereItIs(): void
    {
        [$project, $builder] = $this->factoryProject();
        $project->set(FactoryProjectSettingEnum::APP_REPO->value, 'example-app');
        $builder->set(AgentCustomFieldEnum::MACHINE_ID->value, $this->factoryMachine()->getId());
        $factory = $this->scriptedFactory('{"error":"Argent stays with other-app: in use by run-1","holder":"run-1"}');

        new PointArgentAtProjectAppJob($project)->handle();

        $this->assertCount(1, $factory->commands);
    }

    /** The person's words are quoted into the task; an "Environment:" line among them is not the task's. */
    public function testAQuotedEnvironmentLineDoesNotChangeTheRun(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: "Run it\nEnvironment: local",
            environment: 'prod',
        );

        $text = $this->stepsOf((int) $result['plan_id'])[0]->fullText();

        $this->assertStringContainsString('Environment (quoted): local', $text);
        $this->assertSame(1, preg_match_all('/^Environment:/m', $text));
    }

    public function testAStageWithNoRepositoryAnywhereStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            short_name: 'Reader agent id',
            request: 'Use agent 1357.',
            environment: 'dev',
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('pass repository', (string) ($result['error'] ?? ''));
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testAFixWithNoNameStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->fix()(
            project_id: $project->getId(),
            kind: 'fix',
            repository: 'example-app',
            short_name: '!!!',
            request: 'Use agent 1357.',
            environment: 'dev',
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('fix short name', (string) ($result['error'] ?? ''));
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    public function testATaskOnANamedBranchWorksThereAndTheBaseBranchIsOnlyLookedAt(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $onTicket = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Show the login screen',
            environment: 'dev',
            branch: 'ticket/3-login',
        );
        $onDevelop = $this->task()(
            project_id: $project->getId(),
            repository: 'example-app',
            request: 'Show the home screen',
            environment: 'dev',
            branch: 'develop',
        );

        $ticketStep = $this->stepsOf((int) $onTicket['plan_id'])[0];

        $this->assertSame('ticket/3-login', TaskDirectives::branch($ticketStep->fullText()));
        $developText = $this->stepsOf((int) $onDevelop['plan_id'])[0]->fullText();
        $this->assertTrue($onDevelop['success'], 'develop is a base branch, not a refused one');
        // The checkout stays on the working branch; develop is looked at, then left.
        $this->assertSame(FactoryStage::INTEGRATION_BRANCH, TaskDirectives::branch($developText));
        $this->assertStringContainsString('git switch --detach origin/develop', $developText);
        $this->assertStringContainsString('git switch factory/integration', $developText);
    }

    public function testWithoutABuilderNothingIsStarted(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $project->set(FactoryProjectSettingEnum::BUILDER_AGENT->value, 0);

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'com.example.app',
        );

        $this->assertFalse($result['success'] ?? false);
        $this->assertStringContainsString(FactoryProjectSettingEnum::BUILDER_AGENT->value, (string) $result['error']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
        Queue::assertNotPushed(WakeAgentForTaskJob::class);
    }

    public function testABadBundleIdIsCorrectableAndStartsNothing(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();

        $result = $this->kickoff()(
            $project->getId(),
            'example-app',
            'Example App',
            'not a bundle id',
        );

        $this->assertStringContainsString('not a bundle id', (string) ($result['error'] ?? ''));
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    private function kickoff(): StartAppKickoffTool
    {
        $user = static::$cachedUser;

        return new StartAppKickoffTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    private function task(?Session $chat = null): StartFactoryTaskTool
    {
        $user = static::$cachedUser;

        return new StartFactoryTaskTool($chat)->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    private function uploadsOf(Project $project): int
    {
        return Plan::query()
            ->where('project_id', $project->getId())
            ->where('title', 'like', 'Upload: %')
            ->count();
    }

    private function startRelease(Project $project, FactoryEnvironmentEnum $environment): Plan
    {
        return new StartFactoryStageAction(
            FactoryStage::release($project, 'example-app', environment: $environment),
            $this->orchestrator,
            $this->chatWhereThePersonSaid('Release it on ' . $environment->value),
        )->execute();
    }

    private function upload(?Session $chat = null): StartFactoryUploadTool
    {
        $user = static::$cachedUser;

        return new StartFactoryUploadTool($chat)->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    private function fix(?Session $chat = null): StartFactoryFixTool
    {
        $user = static::$cachedUser;

        return new StartFactoryFixTool($chat)->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    private function factoryMachine(): AgentMachine
    {
        $machine = new AgentMachine();
        $machine->apps_id = app(Apps::class)->getId();
        $machine->companies_id = static::$cachedUser->getCurrentCompany()->getId();
        $machine->name = 'factory ' . uniqid();
        $machine->host = '127.0.0.1';
        $machine->ssh_port = 22;
        $machine->ssh_user = 'factory';
        $machine->ssh_private_key = 'test-key';
        $machine->runtime = 'host';
        $machine->port_range_start = 20000;
        $machine->port_range_end = 20100;
        $machine->max_agents = 4;
        $machine->is_active = true;
        $machine->saveOrFail();

        return $machine;
    }

    /** The factory as the Mac answers it: every command is recorded and gets `$output` back. */
    private function scriptedFactory(string $output): FactoryServeClient
    {
        $machine = new AgentMachine();
        $factory = new class (
            $machine,
            CodingChatSettingEnum::DEFAULT_FACTORY_DIR,
            $output
        ) extends FactoryServeClient {
            /** @var list<string> */
            public array $commands = [];

            public function __construct(
                AgentMachine $machine,
                string $factoryDir,
                private readonly string $output,
            ) {
                parent::__construct($machine, $factoryDir);
            }

            #[Override]
            protected function run(string $command, int $timeout): string
            {
                $this->commands[] = $command;

                return $this->output;
            }
        };
        $this->app->bind(FactoryServeClient::class, static fn (): FactoryServeClient => $factory);

        return $factory;
    }

    /** The orchestrator's chat, with the person's typed message already in its transcript as a turn opens. */
    private function chatWhereThePersonSaid(string ...$words): Session
    {
        return $this->chatOf(array_map(fn (string $said): array => ['user', $said], $words));
    }

    /**
     * A conversation with the orchestrator, oldest turn first: `user` is the person, `assistant` the reply.
     * Keyed to a plan or a project, it is the board session a wake runs on, its `user` turns Kanvas's prompts.
     *
     * @param list<array{0: 'user'|'assistant', 1: string}> $turns
     */
    private function chatOf(array $turns, Plan|Project|null $board = null): Session
    {
        $user = static::$cachedUser;
        $session = Session::create([
            'uuid' => 'factory-chat-' . fake()->unique()->lexify('??????'),
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'entity_namespace' => $board !== null ? $board::class : Users::class,
            'entity_id' => $board?->getId() ?? $user->getId(),
            'agents_id' => $this->orchestrator->getId(),
            'content' => '',
            'user' => ['id' => $user->getId()],
        ]);
        $conversationId = (string) Str::uuid7();

        DB::connection('intelligence')->table('agent_conversations')->insert([
            'id' => $conversationId,
            'user_id' => $user->getId(),
            'agent_id' => $this->orchestrator->getId(),
            'apps_id' => $session->apps_id,
            'companies_id' => $session->companies_id,
            'title' => $session->uuid,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (array_values($turns) as $i => [$role, $said]) {
            $at = now()->subMinutes(count($turns) - $i);

            DB::connection('intelligence')->table('agent_conversation_messages')->insert([
                'id' => (string) Str::uuid7(),
                'conversation_id' => $conversationId,
                'user_id' => $user->getId(),
                'agent' => ProjectManagerAgent::class,
                'role' => $role,
                'content' => $said,
                'attachments' => '[]',
                'usage' => '[]',
                'meta' => '[]',
                'status' => 'completed',
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        return $session;
    }

    private function instructionsOf(Agent $agent): string
    {
        $handler = new ProjectManagerAgent();
        $handler->setConfiguration($agent, user: static::$cachedUser);

        return $handler->instructions();
    }

    private function billing(Session $chat): SetAppBillingTool
    {
        $user = static::$cachedUser;

        return new SetAppBillingTool($chat)->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    private function ticket(?Session $chat = null): StartFactoryTicketTool
    {
        $user = static::$cachedUser;

        return new StartFactoryTicketTool($chat)->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    /**
     * @return list<string>
     */
    private function toolNamesOf(Agent $agent): array
    {
        $handler = new ProjectManagerAgent();
        $handler->setConfiguration($agent, user: static::$cachedUser);

        /** @var array<int, object> $tools */
        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);

        return array_values(array_map(fn (object $tool): string => (string) $tool->getName(), $tools));
    }

    /**
     * @return list<Task>
     */
    private function stepsOf(int $planId): array
    {
        return array_values(Task::query()->where('plan_id', $planId)->orderBy('sequence')->get()->all());
    }
}
