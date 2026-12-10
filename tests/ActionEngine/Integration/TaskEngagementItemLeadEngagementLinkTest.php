<?php

declare(strict_types=1);

namespace Tests\ActionEngine\Integration;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Actions\Models\Action;
use Kanvas\ActionEngine\Actions\Models\CompanyAction;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Pipelines\Models\Pipeline;
use Kanvas\ActionEngine\Pipelines\Models\PipelineStage;
use Kanvas\ActionEngine\Tasks\Actions\ChangeTaskEngagementItemStatusAction;
use Kanvas\ActionEngine\Tasks\Models\TaskEngagementItem;
use Kanvas\ActionEngine\Tasks\Models\TaskList;
use Kanvas\ActionEngine\Tasks\Models\TaskListItem;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Tests\TestCase;

/**
 * Regression: a get-deposit checklist item marked completed by hand (no message) kept a null
 * engagement_end although the lead had a paid deposit, because only a completion that carried the
 * submitted message linked it.
 */
final class TaskEngagementItemLeadEngagementLinkTest extends TestCase
{
    private Pipeline $pipeline;
    private PipelineStage $sentStage;
    private PipelineStage $submittedStage;
    private TaskList $taskList;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Notification::fake();

        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $app = app(Apps::class);

        $this->pipeline = Pipeline::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'name' => 'Deposit Pipeline ' . fake()->uuid(),
            'slug' => 'deposit-pipeline-' . fake()->uuid(),
            'weight' => 0,
        ]);

        $this->sentStage = PipelineStage::create([
            'pipelines_id' => $this->pipeline->getId(),
            'name' => 'Sent',
            'slug' => 'sent',
            'weight' => 1,
        ]);

        $this->submittedStage = PipelineStage::create([
            'pipelines_id' => $this->pipeline->getId(),
            'name' => 'Submitted',
            'slug' => 'submitted',
            'weight' => 2,
        ]);

        $this->taskList = TaskList::create([
            'companies_id' => $company->getId(),
            'apps_id' => $app->getId(),
            'users_id' => $user->getId(),
            'name' => 'Deposit Checklist ' . fake()->uuid(),
            'config' => [],
        ]);

        $this->lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create();
    }

    public function testCompletingWithoutMessageLinksTheLeadsDepositEngagements(): void
    {
        $companyAction = $this->companyAction('get-deposit');
        $item = $this->taskListItem($companyAction, 'Get Deposit Remote');

        $firstSent = $this->engagement($companyAction, $this->sentStage);
        $this->engagement($companyAction, $this->sentStage);
        $this->engagement($companyAction, $this->submittedStage);
        $latestSubmitted = $this->engagement($companyAction, $this->submittedStage);

        $otherAction = $this->companyAction('test-shared-pipeline-action');
        $this->engagement($otherAction, $this->submittedStage);

        $result = $this->complete($item);

        $this->assertSame('completed', $result->status);
        $this->assertSame($firstSent->getId(), $result->engagement_start_id);
        $this->assertSame($latestSubmitted->getId(), $result->engagement_end_id);
    }

    public function testCompletingWithoutAnySubmissionLeavesTheEndEmpty(): void
    {
        $companyAction = $this->companyAction('get-deposit');
        $item = $this->taskListItem($companyAction, 'Get Deposit');

        $sent = $this->engagement($companyAction, $this->sentStage);

        $result = $this->complete($item);

        $this->assertSame($sent->getId(), $result->engagement_start_id);
        $this->assertEmpty($result->engagement_end_id);
    }

    public function testAnExistingEndIsNotReplaced(): void
    {
        $companyAction = $this->companyAction('get-deposit');
        $item = $this->taskListItem($companyAction, 'Get Deposit');

        $original = $this->engagement($companyAction, $this->submittedStage);
        $this->engagement($companyAction, $this->submittedStage);

        $taskEngagementItem = new TaskEngagementItem();
        $taskEngagementItem->task_list_item_id = $item->getId();
        $taskEngagementItem->lead_id = $this->lead->getId();
        $taskEngagementItem->companies_id = $this->lead->companies_id;
        $taskEngagementItem->apps_id = $this->lead->apps_id;
        $taskEngagementItem->users_id = auth()->user()->getId();
        $taskEngagementItem->status = 'in_progress';
        $taskEngagementItem->engagement_end_id = $original->getId();
        $taskEngagementItem->saveOrFail();

        $result = $this->complete($item);

        $this->assertSame($original->getId(), $result->engagement_end_id);
    }

    public function testPerDocumentActionsAreNotLinkedFromTheLead(): void
    {
        $companyAction = $this->companyAction(ActionEnum::GET_DOCS->value);
        $item = $this->taskListItem($companyAction, 'Driver License');

        $this->engagement($companyAction, $this->sentStage);
        $this->engagement($companyAction, $this->submittedStage);

        $result = $this->complete($item);

        $this->assertEmpty($result->engagement_start_id);
        $this->assertEmpty($result->engagement_end_id);
    }

    private function complete(TaskListItem $item): TaskEngagementItem
    {
        $user = auth()->user();

        return new ChangeTaskEngagementItemStatusAction(
            taskListItem: $item,
            lead: $this->lead,
            status: 'completed',
            user: $user,
            app: app(Apps::class),
            company: $user->getCurrentCompany(),
        )->execute();
    }

    private function companyAction(string $slug): CompanyAction
    {
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $app = app(Apps::class);

        $action = Action::firstOrCreate(
            ['slug' => $slug],
            [
                'companies_id' => 0,
                'apps_id' => 0,
                'users_id' => 0,
                'pipelines_id' => $this->pipeline->getId(),
                'name' => $slug,
                'is_active' => 1,
                'is_published' => 1,
                'is_deleted' => 0,
            ],
        );

        return CompanyAction::create([
            'companies_id' => $company->getId(),
            'companies_branches_id' => $company->branch()->firstOrFail()->getId(),
            'apps_id' => $app->getId(),
            'users_id' => $user->getId(),
            'actions_id' => $action->getId(),
            'name' => $slug,
            'pipelines_id' => $this->pipeline->getId(),
            'is_active' => 1,
            'is_published' => 1,
            'weight' => 1,
            'is_deleted' => 0,
        ]);
    }

    private function taskListItem(CompanyAction $companyAction, string $name): TaskListItem
    {
        return TaskListItem::create([
            'task_list_id' => $this->taskList->getId(),
            'companies_action_id' => $companyAction->getId(),
            'name' => $name,
            'config' => [],
            'weight' => 1,
        ]);
    }

    private function engagement(CompanyAction $companyAction, PipelineStage $stage): Engagement
    {
        return Engagement::create([
            'apps_id' => $this->lead->apps_id,
            'companies_id' => $this->lead->companies_id,
            'users_id' => auth()->user()->getId(),
            'companies_actions_id' => $companyAction->getId(),
            'message_id' => 0,
            'leads_id' => $this->lead->getId(),
            'people_id' => $this->lead->people_id,
            'pipelines_stages_id' => $stage->getId(),
            'entity_uuid' => fake()->uuid(),
            'slug' => 'deposit-engagement-' . fake()->uuid(),
        ]);
    }
}
