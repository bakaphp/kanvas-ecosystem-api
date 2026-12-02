<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Social\ReadChannelWindowTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Social\ReadThreadTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Social\SearchChannelMessagesTool;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\Actions\IngestToProjectAction;
use Kanvas\NervousSystem\Project\Actions\PostProjectMessageAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

/**
 * Asked about a project from a DM, the agent knows the project's id and nothing else: its feed is a
 * channel it was never shown, and a meeting on it is a digest whose transcript is an attached file.
 */
final class ProjectFeedReadingToolsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'intelligence', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([WakeAgentForProjectJob::class]);
    }

    public function testTheWindowReadsAProjectFeedByProjectIdAndListsTheTranscriptFile(): void
    {
        $project = $this->project();
        $file = $this->file('meeting-weekly-sync.md');
        $meeting = $this->meetingOn($project, $file);

        $result = $this->window()->__invoke(project_id: $project->getId());

        $this->assertSame('success', $result['status']);
        $this->assertSame($project->default_channel_id, $result['channel_id']);
        $this->assertSame($meeting->getId(), $result['messages'][0]['message_id']);
        $this->assertSame(
            [
                [
                    'filesystem_id' => $file->getId(),
                    'file_name' => 'meeting-weekly-sync.md',
                ],
            ],
            $result['messages'][0]['files']
        );
    }

    public function testAMessageWithNoFileSaysSoWithAnEmptyList(): void
    {
        $project = $this->project();
        new PostProjectMessageAction(
            project: $project,
            verb: 'project-agent-reply',
            content: 'Nothing new on this one.',
        )->execute();

        $result = $this->window()->__invoke(project_id: $project->getId());

        $this->assertSame([], $result['messages'][0]['files']);
    }

    public function testSearchFindsAMeetingOnAProjectFeedByAWordOfItsDigest(): void
    {
        $project = $this->project();
        $word = 'connector' . strtolower(Str::random(8));
        $file = $this->file('meeting-roadmap.md');
        $meeting = $this->meetingOn($project, $file, 'Relevant part: the team agreed to build the ' . $word . '.');
        $this->meetingOn($project, $this->file('meeting-other.md'), 'Relevant part: holiday schedule.');

        $result = $this->search()->__invoke(project_id: $project->getId(), query: $word);

        $this->assertSame('success', $result['status']);
        $this->assertSame([$meeting->getId()], array_column($result['messages'], 'message_id'));
        $this->assertSame($file->getId(), $result['messages'][0]['files'][0]['filesystem_id']);
    }

    public function testAThreadListsTheFilesOfItsRootAndOfEachReply(): void
    {
        $project = $this->project();
        $rootFile = $this->file('meeting-kickoff.md');
        $replyFile = $this->file('follow-up-notes.md');
        $root = $this->meetingOn($project, $rootFile);

        $reply = new PostProjectMessageAction(
            project: $project,
            verb: 'project-agent-reply',
            content: 'Notes from the follow-up attached.',
            parentMessageId: (int) $root->getId(),
        )->execute();
        $reply->addFile($replyFile, $replyFile->name);

        $result = new ReadThreadTool()
            ->withContext($this->kanvasApp(), $this->company(), $this->currentUser())
            ->__invoke(message_id: (int) $reply->getId());

        $this->assertSame($rootFile->getId(), $result['root']['files'][0]['filesystem_id']);
        $this->assertSame($replyFile->getId(), $result['replies'][0]['files'][0]['filesystem_id']);
    }

    public function testAProjectOfAnotherCompanyIsNotReadable(): void
    {
        $foreign = $this->project(Companies::factory()->create());
        $this->meetingOn($foreign, $this->file('meeting-private.md'));

        $window = $this->window()->__invoke(project_id: $foreign->getId());
        $search = $this->search()->__invoke(project_id: $foreign->getId(), query: 'meeting');

        $this->assertSame('error', $window['status']);
        $this->assertStringContainsString('Do not retry', $window['message']);
        $this->assertSame('error', $search['status']);
    }

    public function testAnUnknownProjectIsAnErrorAndNeverFallsBackToAnotherChannel(): void
    {
        $result = $this->window()->__invoke(project_id: PHP_INT_MAX);

        $this->assertSame('error', $result['status']);
        $this->assertArrayNotHasKey('messages', $result);
    }

    public function testTwoProjectsReadInOneTurnEachSpendTheirOwnRunBudget(): void
    {
        $first = $this->window()->setInputs(['project_id' => 11]);
        $second = $this->window()->setInputs(['project_id' => 12]);

        $this->assertNotSame($first->getRunKey(), $second->getRunKey());
        $this->assertStringEndsWith(':project-11', $first->getRunKey());
    }

    private function window(): ReadChannelWindowTool
    {
        return new ReadChannelWindowTool()->withContext($this->kanvasApp(), $this->company(), $this->currentUser());
    }

    private function search(): SearchChannelMessagesTool
    {
        return new SearchChannelMessagesTool()->withContext($this->kanvasApp(), $this->company(), $this->currentUser());
    }

    private function project(?Companies $company = null): Project
    {
        $company ??= $this->company();

        $agent = Agent::factory()
            ->withAppId($this->kanvasApp()->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $this->currentUser()->getId()]);

        return new CreateProjectAction(
            ProjectData::from(
                $this->kanvasApp(),
                $this->currentUser(),
                $company,
                [
                    'title' => 'Feed test ' . Str::random(8),
                    'agent_id' => $agent->id,
                ],
            ),
        )->execute();
    }

    private function meetingOn(
        Project $project,
        Filesystem $file,
        string $digest = 'Relevant part: weekly sync.'
    ): Message {
        return new IngestToProjectAction(
            project: $project,
            type: ProjectIngestTypeEnum::TRANSCRIPT,
            content: 'Full transcript text ' . Str::random(12),
            body: 'Meeting: "Weekly sync"' . "\n\n" . $digest,
            storedFiles: [$file],
        )->execute();
    }

    private function file(string $name): Filesystem
    {
        $file = new Filesystem();
        $file->apps_id = $this->kanvasApp()->getId();
        $file->companies_id = $this->company()->getId();
        $file->users_id = $this->currentUser()->getId();
        $file->name = $name;
        $file->path = 'files/meetings/' . Str::random(12) . '-' . $name;
        $file->url = 'https://files.example.test/meetings/' . Str::random(12) . '-' . $name;
        $file->file_type = 'md';
        $file->size = '2048';
        $file->is_deleted = 0;
        $file->saveOrFail();

        return $file;
    }

    private function kanvasApp(): Apps
    {
        return app(Apps::class);
    }

    private function company(): Companies
    {
        return $this->currentUser()->getCurrentCompany();
    }

    private function currentUser(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }
}
