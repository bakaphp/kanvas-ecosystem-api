<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Jobs\RespondToMentionJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\HandOffToProjectPmTool;
use Kanvas\NervousSystem\Project\Actions\AddProjectMemberAction;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Enums\ProjectMemberRoleEnum;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Jobs\ProcessMessageMentionsJob;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Tests\TestCase;
use Tests\Traits\MakesFilesystemRows;

class HandOffToProjectPmToolTest extends TestCase
{
    use DatabaseTransactions;
    use MakesFilesystemRows;

    protected array $connectionsToTransact = ['mysql', 'intelligence', 'social', 'workflow'];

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

    public function testFilesAreAttachedToTheProjectChannelMessage(): void
    {
        $this->joinProject();
        $file = $this->makeFilesystemRowForCurrentCompany('checkout.png');
        $result = ($this->tool)(
            project: (string) $this->project->id,
            request: 'Fix the error shown.',
            filesystem_ids: [$file->id],
        );
        $this->assertArrayNotHasKey('error', $result);
        $message = $this->project->defaultChannel->messages()->find($result['message_id']);
        $this->assertEquals([$file->id], $message->files->pluck('id')->all());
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

    private function assertRefused(string $reason): void
    {
        $result = ($this->tool)(project: (string) $this->project->id, request: 'Fix checkout.');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString($reason, $result['error']);
        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }
}
