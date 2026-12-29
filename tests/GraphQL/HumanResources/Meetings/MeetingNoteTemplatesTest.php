<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\GenerateMeetingNotesAction;
use Kanvas\HumanResources\Meetings\Notes\Actions\UpdateMeetingActionItemAction;
use Kanvas\HumanResources\Meetings\Notes\Agents\MeetingNotesAgent;
use Kanvas\HumanResources\Meetings\Templates\Enums\BuiltInMeetingNoteTemplateEnum;
use Kanvas\HumanResources\Meetings\Templates\Models\MeetingNoteTemplate;
use Kanvas\Users\Models\Users;
use Tests\GraphQL\HumanResources\Meetings\Concerns\MakesNotedMeetings;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;

class MeetingNoteTemplatesTest extends TestCase
{
    use DatabaseTransactions;
    use MakesNotedMeetings;

    protected $connectionsToTransact = [null, 'hr'];

    private const string TEMPLATE_FIELDS = 'id slug name guidance is_default is_built_in';

    /**
     * What the Meeting Notes agent is handed for this meeting: its brief, and the system instructions.
     *
     * @return array{brief: string, instructions: string}
     */
    private function askedFor(Meeting $meeting): array
    {
        $provider = new FakeNeuronProvider($this->report());

        new GenerateMeetingNotesAction($this->completedTranscript($meeting), $this->notesAgent($provider))->execute();

        return [
            'brief' => (string) FakeNeuronProvider::$lastMessages[0]->getContent(),
            'instructions' => (string) $provider->instructions,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function createTemplate(array $input): TestResponse
    {
        return $this->graphQL('mutation($input: MeetingNoteTemplateInput!) {
            createMeetingNoteTemplate(input: $input) { ' . self::TEMPLATE_FIELDS . ' }
        }', ['input' => $input]);
    }

    /**
     * A template row written straight to the table, for a company the request is not in.
     */
    private function templateOf(Companies $company, string $slug, string $guidance): MeetingNoteTemplate
    {
        return MeetingNoteTemplate::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $this->owner()->getId(),
            'slug' => $slug,
            'name' => Str::headline($slug),
            'guidance' => $guidance,
        ]);
    }

    public function testABuiltInTemplateReachesTheBriefAndLeavesTheInstructionsAlone(): void
    {
        $plain = $this->askedFor($this->recordedMeeting());
        $project = $this->askedFor($this->recordedMeeting(attributes: ['template' => 'project']));

        $this->assertStringNotContainsString('Report template', $plain['brief']);
        $this->assertStringContainsString("\n\nReport template: Project\nWhat this report should emphasise", $project['brief']);
        $this->assertStringContainsString('what is blocked and by whom or what', $project['brief']);
        $this->assertLessThan(
            strpos($project['brief'], "\n\nTranscript:\n"),
            strpos($project['brief'], 'Report template: Project')
        );

        // The reply contract is the agent's own and no template is part of it.
        $this->assertSame($plain['instructions'], $project['instructions']);
        $this->assertSame(
            preg_replace('/\s+/', ' ', trim(new MeetingNotesAgent()->instructions())),
            preg_replace('/\s+/', ' ', trim($project['instructions']))
        );
        $this->assertStringNotContainsString('project meeting', $project['instructions']);
    }

    public function testACompanyOverridesABuiltInTemplateAndChoosesItsDefault(): void
    {
        $overridden = $this->createTemplate([
            'slug' => 'project',
            'name' => 'Quillbrook project',
            'guidance' => 'Always list the Quillbrook milestones that moved.',
        ]);
        $overridden->assertJsonPath('data.createMeetingNoteTemplate.is_built_in', true);
        $overridden->assertJsonPath('data.createMeetingNoteTemplate.is_default', false);

        $project = $this->askedFor($this->recordedMeeting(attributes: ['template' => 'project']));

        $this->assertStringContainsString('Report template: Quillbrook project', $project['brief']);
        $this->assertStringContainsString('Always list the Quillbrook milestones that moved.', $project['brief']);
        $this->assertStringNotContainsString('what is blocked and by whom or what', $project['brief']);
        $this->assertStringNotContainsString('Report template', $this->askedFor($this->recordedMeeting())['brief']);

        $board = $this->createTemplate([
            'name' => 'Board review',
            'guidance' => 'Lead with the numbers the board asked about.',
            'is_default' => true,
        ]);
        $board->assertJsonPath('data.createMeetingNoteTemplate.slug', 'board-review');
        $board->assertJsonPath('data.createMeetingNoteTemplate.is_built_in', false);

        // A meeting that names no template now follows the company's default; one that names one keeps it.
        $this->assertStringContainsString(
            'Lead with the numbers the board asked about.',
            $this->askedFor($this->recordedMeeting())['brief']
        );
        $this->assertStringContainsString(
            'This was a short daily stand-up.',
            $this->askedFor($this->recordedMeeting(attributes: ['template' => 'daily']))['brief']
        );

        // A built-in made the default with no text of the company's keeps the built-in's text.
        $this->createTemplate(['slug' => 'client', 'name' => 'Client', 'is_default' => true])
            ->assertJsonPath('data.createMeetingNoteTemplate.guidance', BuiltInMeetingNoteTemplateEnum::CLIENT->guidance());

        $listed = collect($this->graphQL('{ meetingNoteTemplates { ' . self::TEMPLATE_FIELDS . ' } }')
            ->json('data.meetingNoteTemplates'))->keyBy('slug');

        $this->assertSame(
            ['general', 'project', 'client', 'daily', 'interview', 'board-review'],
            $listed->keys()->all()
        );
        $this->assertSame(['client'], $listed->where('is_default', true)->keys()->all());
        $this->assertNull($listed['daily']['id']);
        $this->assertSame('', $listed['general']['guidance']);
        $this->assertStringContainsString(
            'what was promised to them',
            $this->askedFor($this->recordedMeeting())['brief']
        );
    }

    public function testACompanyWithNoTemplatesOfItsOwnDefaultsToGeneral(): void
    {
        $listed = collect($this->graphQL('{ meetingNoteTemplates { slug is_default is_built_in } }')
            ->json('data.meetingNoteTemplates'));

        $this->assertSame(['general'], $listed->where('is_default', true)->pluck('slug')->all());
        $this->assertTrue($listed->every(static fn (array $template): bool => $template['is_built_in']));
    }

    public function testAMeetingTakesOnlyATemplateItsCompanyHas(): void
    {
        $this->templateOf($this->freshCompany(), 'theirs', 'Another company wrote this.');
        $create = 'mutation($input: MeetingInput!) { createMeeting(input: $input) { id template } }';
        $update = 'mutation($id: ID!, $input: UpdateMeetingInput!) { updateMeeting(id: $id, input: $input) { template } }';
        $input = static fn (?string $template): array => [
            'uuid' => (string) Str::uuid(),
            'title' => 'Quillbrook weekly',
            'template' => $template,
        ];

        $this->graphQL($create, ['input' => $input('nobody-wrote-this')])
            ->assertGraphQLErrorMessage('No meeting note template found with the slug nobody-wrote-this');
        $this->graphQL($create, ['input' => $input('theirs')])
            ->assertGraphQLErrorMessage('No meeting note template found with the slug theirs');

        $created = $this->graphQL($create, ['input' => $input('daily')]);
        $created->assertJsonPath('data.createMeeting.template', 'daily');
        $id = $created->json('data.createMeeting.id');

        $this->graphQL($update, ['id' => $id, 'input' => ['template' => 'theirs']])
            ->assertGraphQLErrorMessage('No meeting note template found with the slug theirs');
        $this->graphQL($update, ['id' => $id, 'input' => ['title' => 'Renamed']])
            ->assertJsonPath('data.updateMeeting.template', 'daily');
        $this->graphQL($update, ['id' => $id, 'input' => ['template' => 'client']])
            ->assertJsonPath('data.updateMeeting.template', 'client');
        $this->graphQL($update, ['id' => $id, 'input' => ['template' => null]])
            ->assertJsonPath('data.updateMeeting.template', null);
    }

    public function testOnlyAnAdminWritesTemplatesAndOnlyItsCompanys(): void
    {
        $mine = (int) $this->createTemplate(['name' => 'Retro', 'guidance' => 'What went well, what did not.'])
            ->json('data.createMeetingNoteTemplate.id');
        $theirs = $this->templateOf($this->freshCompany(), 'theirs', 'Another company wrote this.');
        $update = 'mutation($id: ID!, $input: UpdateMeetingNoteTemplateInput!) {
            updateMeetingNoteTemplate(id: $id, input: $input) { name guidance is_default }
        }';
        $delete = 'mutation($id: ID!) { deleteMeetingNoteTemplate(id: $id) }';

        $this->createTemplate(['name' => 'Retro', 'guidance' => 'Twice.'])
            ->assertGraphQLErrorMessage('The company already has a template with the slug retro');
        $this->createTemplate(['name' => 'No text'])
            ->assertGraphQLErrorMessage('A template needs its guidance text');
        $this->createTemplate(['name' => 'Too long', 'guidance' => str_repeat('a', 4001)])
            ->assertGraphQLValidationKeys(['input.guidance']);
        $this->createTemplate(['slug' => 'Not A Slug', 'name' => 'Bad', 'guidance' => 'x'])
            ->assertGraphQLErrorMessage('A template slug is lowercase letters, digits, "-" and "_", at most 64 characters');

        $this->graphQL($update, ['id' => $mine, 'input' => ['guidance' => 'Start with what went well.', 'is_default' => true]])
            ->assertJsonPath('data.updateMeetingNoteTemplate', [
                'name' => 'Retro',
                'guidance' => 'Start with what went well.',
                'is_default' => true,
            ]);
        $this->graphQL($update, ['id' => $theirs->getId(), 'input' => ['guidance' => 'Taken over.']])
            ->assertGraphQLErrorMessage('No meeting note template found with ID ' . $theirs->getId());
        $this->graphQL($delete, ['id' => $theirs->getId()])
            ->assertGraphQLErrorMessage('No meeting note template found with ID ' . $theirs->getId());
        $this->assertSame('Another company wrote this.', $theirs->refresh()->guidance);

        $admin = $this->owner();
        // A bare factory user has no roles, so isAdmin() is false.
        $this->actingAs(Users::factory()->create(), 'api');
        $refused = 'You are not authorized to perform this action please contact your administrator';

        try {
            $this->createTemplate(['name' => 'Mine now', 'guidance' => 'x'])->assertGraphQLErrorMessage($refused);
            $this->graphQL($update, ['id' => $mine, 'input' => ['guidance' => 'Rewritten']])
                ->assertGraphQLErrorMessage($refused);
            $this->graphQL($delete, ['id' => $mine])->assertGraphQLErrorMessage($refused);
        } finally {
            $this->actingAs($admin, 'api');
        }

        $this->assertSame('Start with what went well.', MeetingNoteTemplate::query()->findOrFail($mine)->guidance);

        // A meeting left on a template that is deleted since follows the company's default again.
        $meeting = $this->recordedMeeting(attributes: ['template' => 'retro']);
        $this->graphQL($delete, ['id' => $mine])->assertJsonPath('data.deleteMeetingNoteTemplate', true);
        $this->assertStringNotContainsString('Report template', $this->askedFor($meeting)['brief']);
    }

    public function testNotesRewrittenWithAnotherTemplateKeepWhatAPersonTicked(): void
    {
        $meeting = $this->recordedMeeting(attributes: ['template' => 'project']);
        $transcript = $this->completedTranscript($meeting);
        $items = ['Probar la subida en S3', 'Avisar al cliente del despliegue'];

        new GenerateMeetingNotesAction($transcript, $this->notesAgent(new FakeNeuronProvider($this->report($items))))->execute();
        $ticked = $meeting->actionItems()->where('text', $items[0])->firstOrFail();
        new UpdateMeetingActionItemAction($ticked, ['is_done' => true])->execute();

        $meeting->update(['template' => 'client']);
        $rewritten = $this->report(['Probar la subida en S3.', 'Enviar la propuesta al cliente']);
        // Read again, as the notes job does: the transcript in hand still holds the meeting as it was.
        new GenerateMeetingNotesAction(
            $transcript->fresh(),
            $this->notesAgent(new FakeNeuronProvider($rewritten))
        )->execute();

        $this->assertStringContainsString(
            'Report template: Client',
            (string) FakeNeuronProvider::$lastMessages[0]->getContent()
        );
        $after = $meeting->actionItems()->get();
        $this->assertTrue($after->firstWhere('id', $ticked->getId())->is_done);
        $this->assertCount(2, $after);
        $this->assertSame('Enviar la propuesta al cliente', $after->last()->text);
    }
}
