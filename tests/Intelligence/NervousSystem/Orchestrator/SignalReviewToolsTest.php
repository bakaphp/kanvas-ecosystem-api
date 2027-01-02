<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Jobs\WakeAgentInSessionJob;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\CreateAndRouteSignalReviewItemTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\DismissSignalReviewItemTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\ListSignalReviewItemsTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\RouteSignalReviewItemTool;
use Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools\SearchSignalDestinationsTool;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\NervousSystem\Orchestrator\Routing\Jobs\RetrySignalTriageJob;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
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
        $name = 'Destination ' . uniqid();
        Queue::fake();
        $db = DB::connection('intelligence');
        $db->beginTransaction();
        $result = $create(
            item_id: $first->id,
            target_type: $type,
            name: $name,
            firstname: 'Contact',
            agent_id: $manager->id,
        );
        $this->assertArrayNotHasKey('error', $result, $result['error'] ?? '');
        $this->assertSame($type, $first->refresh()->destination_type);
        $this->assertNotNull($first->resolved_message_id);
        Queue::assertNotPushed(WakeAgentInSessionJob::class);
        Queue::assertNotPushed(WakeAgentForProjectJob::class);
        foreach (array_keys(Queue::pushedJobs()) as $job) {
            foreach (Queue::pushed($job) as $queued) {
                $this->assertSame('sync', $queued->connection);
            }
        }
        $db->commit();
        $wake = $type === 'project' ? WakeAgentForProjectJob::class : WakeAgentInSessionJob::class;
        if ($type !== 'person') {
            Queue::assertPushed($wake, 1);
        }
        $search = new SearchSignalDestinationsTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $matches = $search($review->approval_message_id, $type, $name)['matches'];
        $this->assertSame([$first->destination_id], array_column($matches, 'target_id'));
        $messages = Message::query()->count();
        $this->assertSame($result, $create($first->id, $type, 'Repeated request'));
        $this->assertSame($before + 1, $records->count());
        $this->assertSame($messages, Message::query()->count());
        $this->assertArrayNotHasKey('error', $route($second->id, $type, $first->destination_id));
        $this->assertSame($first->destination_id, $second->refresh()->destination_id);
        $this->assertSame($type, $second->destination_type);
        $this->assertNotSame($first->resolved_message_id, $second->resolved_message_id);
        if ($type !== 'person') {
            Queue::assertPushed($wake, 2);
        }
        $this->assertSame($this->testUser()->id, $second->resolver_id);
        $this->assertSame('resolved', $review->refresh()->state);
    }

    public function testSeparateApprovalsWakeTheSameProjectAgain(): void
    {
        $this->provision();
        $project = $this->project('Destination');
        $review = $this->hold($project);
        $route = new RouteSignalReviewItemTool()
            ->withContext($this->receiver->app, $this->receiver->company, $this->testUser())
            ->forConversationHuman($this->testUser());
        [$first, $second] = $review->items;
        $this->assertArrayNotHasKey('error', $route($first->id, 'project', $project->id));
        Queue::assertPushed(WakeAgentForProjectJob::class, 1);
        $this->travel(1)->hour();
        $this->assertArrayNotHasKey('error', $route($second->id, 'project', $project->id));
        Queue::assertPushed(WakeAgentForProjectJob::class, 2);
    }

    public function testRetryWaitsForTheOutermostCommit(): void
    {
        DB::connection('intelligence')->transaction(function (): void {
            $this->hold();
            Queue::assertNotPushed(RetrySignalTriageJob::class);
        });
        Queue::assertPushed(RetrySignalTriageJob::class, 1);
    }

    public function testForeignProjectIsNeitherReturnedNorAccepted(): void
    {
        $this->provision();
        $review = $this->hold();
        $context = [$this->receiver->app, $this->receiver->company, $this->testUser()];
        $foreign = $this->makeProject(
            $this->receiver->app,
            $this->freshCompany(),
            $this->testUser(),
            'Outside project',
        );
        $search = new SearchSignalDestinationsTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $route = new RouteSignalReviewItemTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $this->assertSame([], $search($review->approval_message_id, 'project', $foreign->title)['matches']);
        $this->assertArrayHasKey('error', $route($review->items()->sole()->id, 'project', $foreign->id));
        $this->assertSame(0, $foreign->defaultChannel->messages()->count());
    }

    public function testExcerptOnlyTruncatesBeyondTheLimit(): void
    {
        $item = new SignalReviewItem();
        foreach (['Deployment complete', str_repeat('字', 300)] as $text) {
            $item->content = $text;
            $this->assertSame($text, $item->excerpt());
        }
        $item->content .= 'x';
        $this->assertSame(str_repeat('字', 299) . '…', $item->excerpt());
    }

    public function testApproverCanReadOneFullTopicInPages(): void
    {
        $this->provision();
        $review = $this->hold($this->project('Suggestion'));
        $item = $review->items->last();
        $item->content = str_repeat('字', 4000) . 'Details';
        $item->saveOrFail();
        $context = [$this->receiver->app, $this->receiver->company, $this->testUser()];
        $list = new ListSignalReviewItemsTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $this->assertArrayNotHasKey('content', $list()['items'][0]);
        $items = $list(item_id: $item->id)['items'];
        $this->assertCount(1, $items);
        $this->assertSame(4000, $items[0]['next_content_offset']);
        $end = $list(item_id: $item->id, content_offset: $items[0]['next_content_offset'])['items'][0];
        $this->assertNull($end['next_content_offset']);
        $this->assertSame($item->content, $items[0]['content'] . $end['content']);
    }

    public function testQueuePagesWithoutRepeatingTopics(): void
    {
        $this->provision();
        $review = $this->hold();
        $first = $review->items()->sole();
        foreach (range(2, 27) as $index) {
            $copy = $first->replicate();
            $copy->segment_index = $index;
            $copy->external_id = 'topic-' . $index;
            $copy->content = str_repeat('字', 500);
            $copy->saveOrFail();
        }
        $context = [$this->receiver->app, $this->receiver->company, $this->testUser()];
        $list = new ListSignalReviewItemsTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $this->assertCount(10, $list()['items']);
        $page = $list(100);
        $this->assertCount(25, $page['items']);
        $this->assertSame(300, mb_strlen($page['items'][0]['excerpt']));
        $this->assertTrue($page['has_more']);
        $last = $list(before_id: $page['next_before_id']);
        $this->assertFalse($last['has_more']);
        $this->assertSame(
            $review->items()->reorder('id', 'desc')->pluck('id')->all(),
            array_column([...$page['items'], ...$last['items']], 'item_id'),
        );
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
            $this->assertSame([], $list(item_id: $item->id)['items']);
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

    #[TestWith(['sentry'])]
    #[TestWith(['read_ai'])]
    public function testHighConfidenceWaitsForApproval(string $source): void
    {
        $this->provision();
        $target = $this->project('Destination');
        $this->receiver->configuration = ['signal_source' => $source] + $this->receiver->configuration;
        $this->receiver->saveQuietly();
        $payload = match ($source) {
            'sentry' => ['action' => 'created', 'data' => ['issue' => ['id' => random_int(10000, 99999999), 'title' => 'Error']]],
            default => $this->meetingPayload([]),
        };
        StructuredAnonymousAgent::fake([['candidate' => 'project:' . $target->id, 'confidence' => 0.7, 'reason' => 'Match']]);
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, $payload))->execute();
        $review = SignalReview::findOrFail($result['review_id']);
        $this->assertSame($source, $review->source);
        $item = $review->items()->sole();
        $card = Message::findOrFail($review->approval_message_id);
        $excerpt = MessageApproval::context($card)['items'][0]['excerpt'];
        $this->assertNotEmpty($excerpt);
        $this->assertSame($item->excerpt(), $excerpt);
        $this->assertStringContainsString($excerpt, $card->contentText());
        $context = [$this->receiver->app, $this->receiver->company, $this->testUser()];
        $list = new ListSignalReviewItemsTool()->withContext(...$context)->forConversationHuman($this->testUser());
        $this->assertSame($excerpt, $list(message_id: $card->id)['items'][0]['excerpt']);
        $this->assertEquals(0.7, $item->confidence);
        $this->assertSame($target->id, $item->suggested_project_id);
        $this->assertSame(0, $target->defaultChannel->messages()->count());
        $route = new RouteSignalReviewItemTool()->withContext($this->receiver->app, $this->receiver->company, $this->testUser())
            ->forConversationHuman($this->testUser());
        $this->assertArrayNotHasKey('error', $route($item->id, 'project', $target->id));
        $this->assertSame(1, $target->defaultChannel->messages()->count());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testLongTranscriptGroupsSuggestionsByDestination(bool $sameTarget): void
    {
        $this->provision();
        $payload = $this->meetingPayload([]);
        $payload['transcript']['speaker_blocks'][0]['words'] = str_repeat('Topic content. ', 1100);
        StructuredRead::fake([
            ['segments' => [['title' => 'First', 'content' => 'First segment']]],
            ['segments' => [['title' => 'Second', 'content' => 'Second segment']]],
        ]);
        $first = $this->project('First')->id;
        $ids = [$first, $sameTarget ? $first : $this->project('Second')->id];
        StructuredAnonymousAgent::fake(array_map(
            fn (int $id): array => ['candidate' => 'project:' . $id, 'confidence' => 0.9, 'reason' => 'Match'],
            $ids,
        ));
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, $payload))->execute();
        $review = SignalReview::findOrFail($result['review_id'] ?? $result['results'][0]['review_id']);
        $this->assertSame(array_unique($ids), $review->items()->pluck('suggested_project_id')->all());
        if ($sameTarget) {
            $this->assertSame("First segment\n\nSecond\nSecond segment", $review->items()->sole()->content);
        }
    }
}
