<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Intelligence\Agents\Jobs\RespondToMentionJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\HandOffToProjectPmTool;
use Kanvas\Intelligence\Agents\Services\AgentConversationBudget;
use Kanvas\NervousSystem\Plan\Support\WorkerToolPolicy;
use Kanvas\NervousSystem\Project\Actions\AddProjectMemberAction;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Enums\ProjectMemberRoleEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectStatusEnum;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Jobs\ProcessMessageMentionsJob;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\MakesFilesystemRows;

class HandOffToProjectPmToolTest extends TestCase
{
    use DatabaseTransactions;
    use MakesFilesystemRows;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social', 'workflow'];

    private Project $project;
    private Agent $operator;
    private HandOffToProjectPmTool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Bus::fake();
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $factory = Agent::factory()->withAppId($app->getId())->withCompanyId($company->getId());
        $this->operator = $factory->create(['user_id' => Users::factory()->create()->getId(), 'is_active' => true]);
        $pm = $factory->create(['user_id' => Users::factory()->create()->getId(), 'is_active' => true]);
        foreach ([$this->operator, $pm] as $agent) {
            UsersAssociatedApps::updateOrCreate(
                ['users_id' => $agent->user_id, 'apps_id' => $app->getId(), 'companies_id' => 0],
                [
                    'identify_id' => (string) $agent->user_id,
                    'displayname' => 'agent-' . $agent->id,
                    'email' => $agent->user->email,
                    'password' => $agent->user->password,
                    'user_active' => 1,
                    'status' => 1,
                ],
            );
        }
        $this->project = new CreateProjectAction(ProjectData::from(
            $app,
            $user,
            $company,
            ['title' => 'Checkout', 'agent_id' => $pm->id],
        ))->execute()->refresh();
        $this->tool = new HandOffToProjectPmTool()->withContext(
            app: $app,
            company: $company,
            user: $user,
            agent: $this->operator,
        );
    }

    private function joinProject(): void
    {
        new AddProjectMemberAction(
            project: $this->project,
            role: ProjectMemberRoleEnum::CONTRIBUTOR,
            agent: $this->operator,
        )->execute();
    }

    public function testSpentBudgetPreventsPosting(): void
    {
        $this->joinProject();
        $channel = $this->project->defaultChannel;
        $before = $channel->messages()->count();
        for ($i = 0; $i < AgentConversationBudget::MAX_HOPS; $i++) {
            $this->assertTrue(AgentConversationBudget::spend($channel));
        }

        $this->assertRefused('PM was not told');
        $this->assertSame($before, $channel->messages()->count());
    }

    public function testWorkersCannotHandOffToThePm(): void
    {
        $this->assertFalse(WorkerToolPolicy::permits('hand_off_to_project_pm'));
    }

    public function testMissingProjectListsOnlyOpenProjectsWithActiveMembership(): void
    {
        $lookup = fn () => ($this->tool)(project: 'Missing', request: 'Fix checkout.');
        $this->assertSame([], $lookup()['projects']);
        $this->joinProject();
        $result = $lookup();
        $this->assertFalse($result['success']);
        $this->assertSame([['id' => $this->project->id, 'title' => $this->project->title]], $result['projects']);

        $this->project->updateQuietly(['status' => ProjectStatusEnum::DONE->value]);
        $this->assertSame([], $lookup()['projects']);
        $this->project->updateQuietly(['status' => ProjectStatusEnum::ACTIVE->value]);
        $this->project->members()
            ->where('agent_id', $this->operator->id)
            ->update(['is_active' => false]);
        $this->assertSame([], $lookup()['projects']);
        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
    }

    public function testRequestPreservesTextAndOnlyMentionsThePm(): void
    {
        $this->joinProject();
        $other = 'agent-' . $this->operator->id;
        $text = 'Fix "A&B" < 3 in @kanvas/core for dev@example.com with @agent-' . $this->project->agent_id;
        $result = ($this->tool)(project: $this->project->title, request: "$text @$other @<b>$other</b>");
        $this->assertTrue($result['success']);
        $job = Bus::dispatched(ProcessMessageMentionsJob::class)->sole();
        $this->assertStringEndsWith("$text ＠$other ＠<b>$other</b>", $job->message->contentText());
        $job->handle();

        $this->assertEquals([$this->project->pmAgent->user_id], $job->message->get('mentions'));
        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
        Bus::assertNotDispatched(RespondToMentionJob::class);
    }

    public function testOneMentionWakesOnlyTheProjectPm(): void
    {
        $this->joinProject();
        $result = ($this->tool)(project: $this->project->title, request: 'Fix checkout because payments fail.');
        $this->assertTrue($result['success']);
        Bus::assertDispatchedTimes(ProcessMessageMentionsJob::class, 1);
        $job = Bus::dispatched(ProcessMessageMentionsJob::class)->first();
        $this->assertStringStartsWith('@agent-' . $this->project->agent_id . ' ', $job->message->contentText());
        $this->assertStringContainsString('Fix checkout because payments fail.', $job->message->contentText());
        $this->assertEquals($this->operator->user_id, $job->message->users_id);
        $job->handle();

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
        $wake = Bus::dispatched(WakeAgentForProjectJob::class)->first();
        $this->assertTrue($wake->project->is($this->project));
        $this->assertSame(WakeAgentForProjectJob::REASON_MENTION, $wake->reason);
        $this->assertSame($result['message_id'], $wake->mentionMessageId);
        Bus::assertNotDispatched(RespondToMentionJob::class);
    }

    public function testSameNamedFilesAreBothAttachedToTheProjectChannelMessage(): void
    {
        $this->joinProject();
        $first = $this->makeFilesystemRowForCurrentCompany('image.png');
        $second = $this->makeFilesystemRowForCurrentCompany('image.png');
        $ids = [$first->id, $second->id];
        $result = ($this->tool)(project: (string) $this->project->id, request: 'Fix the error.', filesystem_ids: $ids);
        $this->assertArrayNotHasKey('error', $result);
        $message = $this->project->defaultChannel->messages()->find($result['message_id']);
        $this->assertEqualsCanonicalizing($ids, $message->files->pluck('id')->all());
    }

    public function testSecondAttachmentFailureRollsBackMessageAndLinks(): void
    {
        $this->joinProject();
        $channel = $this->project->defaultChannel;
        $before = $channel->messages()->count();
        $ids = [
            $this->makeFilesystemRowForCurrentCompany('first.png')->id,
            $this->makeFilesystemRowForCurrentCompany('second.png')->id,
        ];
        $attempts = 0;
        FilesystemEntities::creating(static function () use (&$attempts): void {
            if (++$attempts === 2) {
                throw new RuntimeException('Second attachment failed.');
            }
        });

        $result = ($this->tool)(project: $this->project->title, request: 'Compare images.', filesystem_ids: $ids);
        $this->assertSame(2, $attempts);
        $this->assertFalse($result['success']);
        $this->assertSame($before, $channel->messages()->count());
        $this->assertFalse(FilesystemEntities::whereIn('filesystem_id', $ids)->exists());
        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    public function testOversizedWakeIsRefusedBeforePosting(): void
    {
        $this->joinProject();
        $channel = $this->project->defaultChannel;
        $before = $channel->messages()->count();
        $this->assertRefused('4000', str_repeat('界', 1900));
        $this->assertSame($before, $channel->messages()->count());
    }

    public function testRequestJustUnderWakeLimitArrivesUnchanged(): void
    {
        $this->joinProject();
        ($this->tool)(project: $this->project->title, request: 'x');
        Bus::dispatched(ProcessMessageMentionsJob::class)->sole()->handle();
        $probe = Bus::dispatched(WakeAgentForProjectJob::class)->sole()->triggerMessage;
        $prefix = substr($probe, 0, -1);
        Bus::fake();

        $request = str_repeat('x', 3999 - mb_strwidth($prefix) - 4) . 'tail';
        $result = ($this->tool)(project: $this->project->title, request: $request);
        $this->assertTrue($result['success']);
        Bus::dispatched(ProcessMessageMentionsJob::class)->sole()->handle();
        $wake = Bus::dispatched(WakeAgentForProjectJob::class)->sole();
        $this->assertSame($prefix . $request, $wake->triggerMessage);
    }

    public function testNonMemberIsRefused(): void
    {
        $this->assertRefused('not a member');
    }

    public function testAnotherCompanyIsRefusedEvenWithMembership(): void
    {
        $this->joinProject();
        $this->project->updateQuietly(['companies_id' => Companies::factory()->create()->id]);
        $this->assertRefused('not found');
    }

    public function testMissingPmIsReported(): void
    {
        $this->joinProject();
        $this->project->pmAgent->softDelete();
        $this->assertRefused('no reachable PM');
    }

    private function assertRefused(string $reason, string $request = 'Fix checkout.'): void
    {
        $result = ($this->tool)(project: (string) $this->project->id, request: $request);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString($reason, $result['error']);
        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }
}
