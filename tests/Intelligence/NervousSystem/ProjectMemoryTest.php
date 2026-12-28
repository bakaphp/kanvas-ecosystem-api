<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Commerce\ShoppingAssistantAgent;
use Kanvas\Intelligence\Agents\Neuron\Machines\OperatorAgent;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\UpdateProjectMemoryAction;
use Kanvas\NervousSystem\Project\Enums\ProjectMemoryTypeEnum;
use Kanvas\NervousSystem\Project\Jobs\UpdateProjectMemoryJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Services\ProjectContextService;
use Kanvas\NervousSystem\Project\Services\ProjectMemoryService;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\StructuredAnonymousAgent;
use ReflectionMethod;
use Tests\Intelligence\NervousSystem\Concerns\BuildsProjectBoard;
use Tests\TestCase;

final class ProjectMemoryTest extends TestCase
{
    use BuildsProjectBoard;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social', 'crm', 'hr'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function testAPlanThatClosesUpdatesTheProjectsMemory(): void
    {
        $project = $this->makeProject('Landing page');
        $plan = $this->planUnderProject($project, 'Research');

        $plan->update(['status' => PlanStatusEnum::BLOCKED->value]);
        Queue::assertNotPushed(UpdateProjectMemoryJob::class);

        $plan->update(['status' => PlanStatusEnum::DONE->value]);
        Queue::assertPushed(
            UpdateProjectMemoryJob::class,
            fn (UpdateProjectMemoryJob $job): bool => $job->project->is($project)
        );
    }

    public function testTheSummaryIsOneMessageUpdatedInPlaceAndDecisionsArePostedOnce(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'The form posts to the lead receiver.');
        StructuredAnonymousAgent::fake([
            $this->answer('Research is done.', ['Use the lead receiver, because it needs no backend.']),
            $this->answer('The page is live.', ['Use the lead receiver, because it needs no backend.']),
        ]);

        $first = new UpdateProjectMemoryAction($project)->execute();
        $this->travel(5)->minutes();
        $this->closedPlan($project, 'Build', 'Page built in PR 12.');
        $second = new UpdateProjectMemoryAction($project)->execute();

        $this->assertTrue($first->is($second));
        $this->assertStringContainsString('The page is live.', new ProjectMemoryService()->text($project));
        $this->assertSame(1, $this->posted($project, ProjectMemoryTypeEnum::SUMMARY));
        $this->assertSame(1, $this->posted($project, ProjectMemoryTypeEnum::DECISION));
        $this->assertSame(['project-' . $project->getId()], $second->tags()->pluck('name')->all());

        StructuredAnonymousAgent::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Page built in PR 12.')
                && str_contains($prompt->prompt, 'Research is done.')
                && ! str_contains($prompt->prompt, 'The form posts to the lead receiver.')
        );
    }

    public function testWhatAPersonCorrectedIsWhereTheNextUpdateStarts(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Launch is in March.');
        StructuredAnonymousAgent::fake([$this->answer('Launch is in March.'), $this->answer('Launch is in April.')]);
        $summary = new UpdateProjectMemoryAction($project)->execute();

        $summary->message = [...$summary->getMessage(), 'content' => 'Launch moved to April.'];
        $summary->saveOrFail();
        $this->assertSame('Launch moved to April.', new ProjectMemoryService()->text($project));

        $this->travel(5)->minutes();
        $this->closedPlan($project, 'Copy', 'Copy written.');
        new UpdateProjectMemoryAction($project)->execute();

        StructuredAnonymousAgent::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Launch moved to April.')
        );
    }

    public function testDeletingTheSummaryStartsItOver(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Research result.');
        StructuredAnonymousAgent::fake([
            $this->answer('Wrong from the start.', ['Launch in March.']),
            $this->answer('Written again.', ['Launch in March.']),
        ]);
        $summary = new UpdateProjectMemoryAction($project)->execute();
        $project->refresh()->defaultChannel->messages()->get()->each->delete();
        $this->assertNull(new ProjectMemoryService()->text($project));

        $again = new UpdateProjectMemoryAction($project)->execute();

        $this->assertTrue($summary->is($again));
        $this->assertStringContainsString('Written again.', new ProjectMemoryService()->text($project));
        $this->assertSame(0, $this->posted($project, ProjectMemoryTypeEnum::DECISION));
        StructuredAnonymousAgent::assertNotPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Wrong from the start.')
        );
    }

    public function testNoClosedPlanIsSkippedWhenManyCloseTogether(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Research result.');
        StructuredAnonymousAgent::fake(fn (): array => $this->answer('Going well.'));
        new UpdateProjectMemoryAction($project)->execute();

        // What the API stores when a person edits it: the content alone.
        $summary = new ProjectMemoryService()->summary($project);
        $summary->message = ['content' => 'Corrected by a person.'];
        $summary->saveOrFail();

        $this->freezeSecond();
        foreach (range(1, 7) as $number) {
            $this->closedPlan($project, "Plan {$number}", "Result number {$number}.", minutesLater: 0);
        }
        foreach (range(1, 21) as $number) {
            $this->planUnderProject($project, "Dropped {$number}", status: PlanStatusEnum::CANCELLED);
        }

        $this->assertNotNull(new UpdateProjectMemoryAction($project)->execute());
        $this->assertNotNull(new UpdateProjectMemoryAction($project)->execute());
        $this->assertNull(new UpdateProjectMemoryAction($project)->execute());

        foreach (range(1, 7) as $number) {
            StructuredAnonymousAgent::assertPrompted(
                fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "Result number {$number}.")
            );
        }
    }

    public function testACorrectionMadeWhileTheModelWritesIsNotOverwritten(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Research result.');
        $asked = 0;
        StructuredAnonymousAgent::fake(function () use ($project, &$asked): array {
            if (++$asked === 2) {
                $summary = new ProjectMemoryService()->summary($project);
                $summary->message = [...$summary->getMessage(), 'content' => 'Launch moved to April.'];
                $summary->saveOrFail();
            }

            return $this->answer("Answer {$asked}.", ["Decision {$asked}."]);
        });
        new UpdateProjectMemoryAction($project)->execute();
        $this->closedPlan($project, 'Copy', 'Copy written.');

        new UpdateProjectMemoryAction($project)->execute();
        $this->assertSame('Launch moved to April.', new ProjectMemoryService()->text($project));
        $this->assertSame(1, $this->posted($project, ProjectMemoryTypeEnum::DECISION));
        $this->assertSame(1, $this->ledgerEvents($project, 'project.memory.updated'));

        new UpdateProjectMemoryAction($project)->execute();
        $this->assertStringContainsString('Answer 3.', new ProjectMemoryService()->text($project));
        $this->assertSame(2, $this->posted($project, ProjectMemoryTypeEnum::DECISION));
        StructuredAnonymousAgent::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Launch moved to April.')
        );
    }

    public function testNothingClosedOrNothingReportedCostsNoModelCall(): void
    {
        $project = $this->makeProject('Quiet');
        $this->planUnderProject($project, 'Still open');
        $this->planUnderProject($project, 'Dropped before any work', status: PlanStatusEnum::CANCELLED);
        StructuredAnonymousAgent::fake()->preventStrayPrompts();

        $this->assertNull(new UpdateProjectMemoryAction($project)->execute());
        StructuredAnonymousAgent::assertNeverPrompted();
    }

    public function testAFailedUpdateKeepsTheSummaryIsShownAndIsCaughtUpNextTime(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Research result.');
        StructuredAnonymousAgent::fake([
            $this->answer('Research is done.'),
            $this->answer(''),
            $this->answer('All caught up.'),
        ]);
        new UpdateProjectMemoryJob($project)->handle();
        Queue::assertPushed(UpdateProjectMemoryJob::class, 1);

        $this->travel(5)->minutes();
        $this->closedPlan($project, 'Build', 'Build result.');
        new UpdateProjectMemoryJob($project)->handle();

        $this->assertStringContainsString('Research is done.', new ProjectMemoryService()->text($project));
        $this->assertSame(1, $this->ledgerEvents($project, 'project.memory.failed'));

        $this->travel(5)->minutes();
        new UpdateProjectMemoryJob($project)->handle();
        $this->assertStringContainsString('All caught up.', new ProjectMemoryService()->text($project));
    }

    public function testThePmsBundleCarriesTheMemoryOnce(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Research result.');
        StructuredAnonymousAgent::fake([$this->answer('The form posts to the receiver.')]);
        new UpdateProjectMemoryAction($project)->execute();

        $bundle = new ProjectContextService()->buildContextBundle($project)->toArray();
        $this->assertStringContainsString('The form posts to the receiver.', $bundle['memory']);
        $this->assertStringNotContainsString(
            'The form posts to the receiver.',
            (string) json_encode($bundle['recent_messages'])
        );
    }

    public function testWhoeverWorksOnTheProjectStartsFromTheMemoryAndACustomerNeverDoes(): void
    {
        $project = $this->makeProject('Landing page');
        $this->closedPlan($project, 'Research', 'Research result.');
        StructuredAnonymousAgent::fake([$this->answer('The form posts to the receiver.')]);
        new UpdateProjectMemoryAction($project)->execute();
        $plan = $this->planUnderProject($project, 'Build');

        $instructions = function (string $handler, Agent $agent, Plan|Task|null $entity = null) use ($plan): string {
            $instance = new $handler();
            $instance->setConfiguration(agent: $agent, entity: $entity ?? $plan, user: auth()->user());

            return $instance->instructions();
        };
        $coding = new ReflectionMethod(RunTaskWorkerJob::class, 'factoryBrief')
            ->invoke(new RunTaskWorkerJob($plan->tasks()->firstOrFail()));

        $this->assertStringContainsString('The form posts to the receiver.', $coding);
        $owner = $this->makeAgent();
        $task = $plan->tasks()->firstOrFail();
        $handlers = [
            SystemUserAgent::class,
            SelfHostedProgrammingAgent::class,
            OperatorAgent::class,
        ];
        foreach ($handlers as $handler) {
            foreach ([$plan, $task] as $entity) {
                $text = $instructions($handler, $owner, $entity);
                $this->assertSame(1, substr_count($text, 'The form posts to the receiver.'), $handler);
            }
        }
        $this->assertStringNotContainsString(
            'The form posts to the receiver.',
            $instructions(ProjectManagerAgent::class, $owner),
            'It manages another project, and the memory would read as that one\'s.'
        );
        $this->assertStringNotContainsString('receiver', $instructions(ShoppingAssistantAgent::class, $owner, $task));
        $this->assertStringNotContainsString(
            'ALREADY KNOWS',
            $instructions(SystemUserAgent::class, $owner, $this->planUnderProject($this->makeProject('Another'), 'Next'))
        );

        $project->forceFill(['agent_id' => $owner->getId()])->saveQuietly();
        $plan->unsetRelation('project');
        $forThePm = $instructions(ProjectManagerAgent::class, $owner);
        $this->assertSame(1, substr_count($forThePm, 'The form posts to the receiver.'));
        $this->assertStringContainsString('CURRENT PROJECT', $forThePm);
        $this->assertSame(
            1,
            substr_count($instructions(SystemUserAgent::class, $owner), 'The form posts to the receiver.'),
            'A PM without the bundle still gets it.'
        );
    }

    private function closedPlan(
        Project $project,
        string $title,
        string $result,
        int $minutesLater = 1
    ): Plan {
        $plan = $this->planUnderProject($project, $title);
        $plan->tasks()->firstOrFail()->forceFill([
            'status' => TaskStatusEnum::DONE->value,
            'result' => ['worker_summary' => $result],
        ])->saveQuietly();
        $plan->status = PlanStatusEnum::DONE->value;
        $plan->saveQuietly();
        // The job runs a minute after the close.
        if ($minutesLater > 0) {
            $this->travel($minutesLater)->minutes();
        }

        return $plan;
    }

    /**
     * @param list<string> $newDecisions
     *
     * @return array<string, mixed>
     */
    private function answer(string $whereWeAre, array $newDecisions = []): array
    {
        return [
            'where_we_are' => $whereWeAre,
            'done' => ['Research'],
            'decisions' => $newDecisions,
            'learned' => [],
            'open_questions' => [],
            'next_step' => 'Build it.',
            'new_decisions' => $newDecisions,
        ];
    }

    private function ledgerEvents(Project $project, string $type): int
    {
        return Event::query()
            ->where('source_entity_type', Project::class)
            ->where('source_entity_id', $project->getId())
            ->where('event_type', $type)
            ->count();
    }

    private function posted(Project $project, ProjectMemoryTypeEnum $type): int
    {
        return $project->refresh()->defaultChannel->messages()
            ->whereHas('messageType', fn ($query) => $query->where('verb', $type->value))
            ->count();
    }
}
