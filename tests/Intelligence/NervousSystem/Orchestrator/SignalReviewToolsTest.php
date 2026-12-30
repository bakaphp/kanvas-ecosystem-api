<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\CreateAndRouteSignalReviewItemTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\DismissSignalReviewItemTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\ListSignalReviewItemsTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\RouteSignalReviewItemTool;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Laravel\Ai\StructuredAnonymousAgent;
use PHPUnit\Framework\Attributes\TestWith;

final class SignalReviewToolsTest extends SignalReviewTestCase
{
    #[TestWith(['project', Project::class])]
    #[TestWith(['deal', Deal::class])]
    #[TestWith(['lead', Lead::class])]
    #[TestWith(['organization', Organization::class])]
    #[TestWith(['person', People::class])]
    public function testCreateOnceAndRedirectAnotherTopic(string $type, string $model): void
    {
        $this->provision();
        $company = $this->receiver->company;
        $this->agentOfType($company, SalesManagerAgent::class);
        $manager = $this->agentOfType($company, ProjectManagerAgent::class);
        $review = $this->hold($this->project('Initial suggestion'));
        [$first, $second] = $review->items;
        $context = [$this->receiver->app, $company, $this->testUser()];
        $create = new CreateAndRouteSignalReviewItemTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $route = new RouteSignalReviewItemTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $records = $model::query()->fromApp($this->receiver->app)->fromCompany($company);
        $before = $records->count();
        $result = $create(
            item_id: $first->id,
            target_type: $type,
            name: 'Destination ' . uniqid(),
            firstname: 'Contact',
            agent_id: $manager->id,
        );
        $this->assertArrayNotHasKey('error', $result, $result['error'] ?? '');
        $this->assertSame($type, $first->refresh()->destination_type);
        $this->assertNotNull($first->resolved_message_id);
        $messages = Message::query()->count();
        $this->assertSame($result, $create($first->id, $type, 'Repeated request'));
        $this->assertSame($before + 1, $records->count());
        $this->assertSame($messages, Message::query()->count());
        $this->assertArrayNotHasKey('error', $route($second->id, $type, $first->destination_id));
        $this->assertSame($first->destination_id, $second->refresh()->destination_id);
        $this->assertSame($type, $second->destination_type);
        $this->assertSame($this->testUser()->id, $second->resolver_id);
        $this->assertSame('resolved', $review->refresh()->state);
    }

    public function testHumanAuthorityRequiredBeforeCreationOrDelivery(): void
    {
        $this->provision();
        $project = $this->project('Destination');
        $item = $this->hold()->items()->sole();
        $context = [$this->receiver->app, $this->receiver->company, $this->testUser()];
        $count = People::query()->count();
        foreach ([null, Users::factory()->create()] as $human) {
            $create = new CreateAndRouteSignalReviewItemTool()->withContext(...$context)->forConversationHuman($human);
            $route = new RouteSignalReviewItemTool()->withContext(...$context)->forConversationHuman($human);
            $dismiss = new DismissSignalReviewItemTool()->withContext(...$context)->forConversationHuman($human);
            $list = new ListSignalReviewItemsTool()->withContext(...$context)->forConversationHuman($human);
            $this->assertSame([], $list()['items']);
            $this->assertArrayHasKey('error', $create($item->id, 'person', 'Contact'));
            $this->assertArrayHasKey('error', $route($item->id, 'project', $project->id));
            $this->assertArrayHasKey('error', $dismiss($item->id, 'Duplicate'));
        }
        $this->assertSame($count, People::query()->count());
        $this->assertSame(0, $project->defaultChannel->messages()->count());
        $this->assertNull($item->refresh()->resolved_at);
    }

    public function testDismissalRequiresReasonAndClosesReview(): void
    {
        $this->provision();
        $review = $this->hold();
        $item = $review->items()->sole();
        $context = [$this->receiver->app, $this->receiver->company, $this->testUser()];
        $list = new ListSignalReviewItemsTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $request = Message::findOrFail($review->approval_message_id)->pendingApproval();
        $request->approvers()->where('users_id', $this->testUser()->id)
            ->update(['users_id' => Users::factory()->create()->id]);
        $this->assertNull($request->liveApproverRow($this->testUser()));
        $this->assertContains($item->id, array_column($list()['items'], 'item_id'));
        $this->assertNull($request->liveApproverRow($this->testUser()));
        $dismiss = new DismissSignalReviewItemTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $this->assertArrayHasKey('error', $dismiss($item->id, '  '));
        $this->assertArrayNotHasKey('error', $dismiss($item->id, 'Duplicate'));
        $this->assertSame('dismissed', $item->refresh()->status->value);
        $this->assertNotNull($item->resolved_at);
        $this->assertSame($this->testUser()->id, $item->resolver_id);
        $this->assertSame('Duplicate', $item->dismissal_reason);
        $this->assertSame('resolved', $review->refresh()->state);
        $this->assertDatabaseHas('nervous_system_events', ['event_type' => 'orchestrator.signal.dismissed'], 'intelligence');
    }

    #[TestWith(['email'])]
    #[TestWith(['sentry'])]
    #[TestWith(['read_ai'])]
    public function testHighConfidenceWaitsForApproval(string $source): void
    {
        $this->provision();
        $target = $this->project('Destination');
        $this->receiver->configuration = ['signal_source' => $source] + $this->receiver->configuration;
        $this->receiver->saveQuietly();
        $payload = match ($source) {
            'email' => ['subject' => 'Update', 'body' => 'Deployment complete.', 'message_id' => 'mail-1'],
            'sentry' => ['action' => 'created', 'data' => ['issue' => ['id' => random_int(10000, 99999999), 'title' => 'Error']]],
            default => $this->meetingPayload([]),
        };
        StructuredAnonymousAgent::fake([['candidate' => 'project:' . $target->id, 'confidence' => 0.7, 'reason' => 'Match']]);
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, $payload))->execute();
        $review = SignalReview::findOrFail($result['review_id']);
        $this->assertSame($source, $review->source);
        $item = $review->items()->sole();
        $this->assertEquals(0.7, $item->confidence);
        $this->assertSame($target->id, $item->suggested_project_id);
        $this->assertSame(0, $target->defaultChannel->messages()->count());
        $route = new RouteSignalReviewItemTool()->withContext($this->receiver->app, $this->receiver->company, $this->testUser())
            ->forConversationHuman($this->testUser());
        $this->assertArrayNotHasKey('error', $route($item->id, 'project', $target->id));
        $this->assertSame(1, $target->defaultChannel->messages()->count());
    }

    public function testLongTranscriptProducesIndependentSuggestions(): void
    {
        $this->provision();
        $payload = $this->meetingPayload([]);
        $payload['transcript']['speaker_blocks'][0]['words'] = str_repeat('Topic content. ', 1100);
        StructuredRead::fake([
            ['segments' => [['title' => 'First', 'content' => 'First segment']]],
            ['segments' => [['title' => 'Second', 'content' => 'Second segment']]],
        ]);
        $ids = [$this->project('First')->id, $this->project('Second')->id];
        StructuredAnonymousAgent::fake(array_map(
            fn (int $id): array => ['candidate' => 'project:' . $id, 'confidence' => 0.9, 'reason' => 'Match'],
            $ids,
        ));
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, $payload))->execute();
        $review = SignalReview::findOrFail($result['results'][0]['review_id']);
        $this->assertSame($ids, $review->items()->pluck('suggested_project_id')->all());
    }
}
