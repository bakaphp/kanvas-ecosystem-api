<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\GenerateMeetingNotesAction;
use Kanvas\HumanResources\Meetings\Notes\Actions\SaveMeetingNoteAction;
use Kanvas\HumanResources\Meetings\Notes\Actions\UpdateMeetingActionItemAction;
use Kanvas\HumanResources\Meetings\Notes\Agents\MeetingNotesAgent;
use Kanvas\HumanResources\Meetings\Notes\DataTransferObject\MeetingNote as MeetingNoteData;
use Kanvas\HumanResources\Meetings\Notes\Services\MeetingNotesAgentService;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\CreateMeetingTranscriptAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\StoreMeetingTranscriptSegmentsAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\UpdateMeetingTranscriptSpeakerAction;
use Kanvas\HumanResources\Meetings\Transcripts\DataTransferObject\MeetingTranscript as MeetingTranscriptData;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;

class GenerateMeetingNotesTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'hr'];

    private function meeting(): Meeting
    {
        $meeting = Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'users_id' => auth()->user()->getId(),
            'title' => 'Weekly sync',
        ]);

        new AttachMeetingRecordingAction(
            MeetingRecordingData::from($meeting, [
                'storage_key' => 'meetings/' . $meeting->uuid . '/audio.webm',
                'mime_type' => 'audio/webm',
                'size_bytes' => 1000,
                'sha256' => hash('sha256', $meeting->uuid),
            ]),
        )->execute();

        return $meeting;
    }

    private function transcript(Meeting $meeting, bool $completed = true): MeetingTranscript
    {
        $transcript = new CreateMeetingTranscriptAction(
            new MeetingTranscriptData($meeting, 'gemini', 'gemini-3.5-transcribe'),
        )->execute();

        if (! $completed) {
            return $transcript;
        }

        return new StoreMeetingTranscriptSegmentsAction($transcript, [
            ['text' => 'Empezamos la reunión.', 'speaker_label' => 'spk:0', 'source_key' => 'part-1'],
            ['text' => 'La subida ya funciona.', 'speaker_label' => 'spk:1', 'source_key' => 'part-1'],
            ['text' => 'Seguimos con las notas.', 'speaker_label' => 'spk:0', 'source_key' => 'part-2'],
            ['text' => 'Ruido de fondo.'],
        ])->execute();
    }

    private function agentAnswering(string $reply): MeetingNotesAgent
    {
        return new MeetingNotesAgent()->runWith(new FakeNeuronProvider($reply), 'fake');
    }

    public function testTheEnhancedNoteIsWrittenFromTheTranscriptAndRewrittenByALaterOne(): void
    {
        $meeting = $this->meeting();
        $transcript = $this->transcript($meeting);
        new UpdateMeetingTranscriptSpeakerAction($transcript->speakers()->orderBy('id')->firstOrFail(), 'Frederick')->execute();
        $manual = new SaveMeetingNoteAction(new MeetingNoteData($meeting, 'Revisar el límite de 512 MB.'))->execute();

        $note = new GenerateMeetingNotesAction($transcript, $this->agentAnswering("## Resumen\nSe revisó la subida.\n"))->execute();

        $this->assertSame('enhanced', $note->kind->value);
        $this->assertSame("## Resumen\nSe revisó la subida.", $note->body);
        $this->assertSame($transcript->getId(), $note->meeting_transcripts_id);
        $this->assertSame('Revisar el límite de 512 MB.', $manual->refresh()->body);

        $brief = (string) FakeNeuronProvider::$lastMessages[0]->getContent();
        $this->assertStringContainsString('Meeting: Weekly sync', $brief);
        $this->assertStringContainsString("The person's own notes:\nRevisar el límite de 512 MB.", $brief);
        $this->assertStringContainsString(
            "Frederick: Empezamos la reunión.\nSpeaker 1: La subida ya funciona.\nSpeaker 2: Seguimos con las notas.\nRuido de fondo.",
            $brief
        );

        $later = new GenerateMeetingNotesAction($this->transcript($meeting), $this->agentAnswering('## Resumen v2'))->execute();

        $this->assertSame($note->getId(), $later->getId());
        $this->assertSame('## Resumen v2', $later->body);
        $this->assertCount(2, $meeting->notes()->get());

        $late = new GenerateMeetingNotesAction($transcript, $this->agentAnswering('## Resumen viejo'))->execute();

        $this->assertNull($late);
        $this->assertSame('## Resumen v2', $later->refresh()->body);
    }

    public function testNoNoteIsWrittenFromAnUnfinishedTranscriptOrAnEmptyReply(): void
    {
        $meeting = $this->meeting();

        try {
            new GenerateMeetingNotesAction($this->transcript($meeting, completed: false), $this->agentAnswering('## Resumen'))->execute();
            $this->fail('An unfinished transcript produced a note');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is not completed', $e->getMessage());
        }

        try {
            new GenerateMeetingNotesAction($this->transcript($meeting), $this->agentAnswering("  \n"))->execute();
            $this->fail('An empty reply produced a note');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('answered with nothing', $e->getMessage());
        }

        $this->assertCount(0, $meeting->notes()->get());
    }

    public function testWithoutACompanyAgentTheAppGeminiModelWritesTheNote(): void
    {
        $meeting = $this->meeting();
        $app = $meeting->app;

        if ((string) $app->get(ConfigurationEnum::GEMINI_KEY->value) === '') {
            $this->expectException(ValidationException::class);
        }

        $handler = new MeetingNotesAgentService()->handlerFor($meeting);

        $this->assertSame(
            (string) ($app->get(ConfigurationEnum::GEMINI_MODEL->value) ?: MeetingNotesAgent::DEFAULT_MODEL),
            $handler->resolvedModelName()
        );
        $this->assertSame('gemini', $handler->providerName());
    }

    public function testSpeakersWhoseSourceAndLabelJoinToTheSameTextStayApart(): void
    {
        $transcript = new StoreMeetingTranscriptSegmentsAction($this->transcript($this->meeting(), false), [
            ['text' => 'Uno.', 'speaker_label' => 'c', 'source_key' => 'a|b'],
            ['text' => 'Dos.', 'speaker_label' => 'b|c', 'source_key' => 'a'],
        ])->execute();

        $this->assertSame(2, $transcript->speakers()->count());
        $this->assertSame(2, $transcript->segments()->distinct()->count('meeting_transcript_speakers_id'));
    }

    private function report(array $actionItems): string
    {
        return json_encode([
            'headline' => 'Subida por partes lista',
            'overview' => 'Se revisó la subida y quedó aprobada.',
            'key_points' => ['La subida funciona', ''],
            'decisions' => ['Se despliega el viernes'],
            'key_questions' => [
                ['question' => '¿Quién prueba en S3?', 'answer' => '', 'at_seconds' => 12],
                ['question' => '¿Cuándo sale?', 'answer' => 'El viernes', 'at_seconds' => null],
            ],
            'chapters' => [['title' => 'Subida', 'summary' => 'Estado', 'start_seconds' => 0, 'end_seconds' => 60]],
            'action_items' => $actionItems,
            'sentiment' => 'Positive',
            'score' => 140,
        ]);
    }

    public function testTheReportIsStoredAsDataAndARewriteKeepsWhatThePersonDidToAnActionItem(): void
    {
        $meeting = $this->meeting();
        $first = $this->report([
            ['text' => 'Probar la subida en S3', 'owner' => 'Frederick', 'due_at' => '2026-12-31', 'at_seconds' => 30],
            ['text' => 'Avisar al cliente', 'owner' => ['Ana', 'Luis'], 'due_at' => 'pronto', 'at_seconds' => null],
            ['text' => 'Borrar los archivos viejos'],
        ]);

        $note = new GenerateMeetingNotesAction($this->transcript($meeting), $this->agentAnswering("```json\n" . $first . "\n```"))->execute();
        $insights = $meeting->insights()->firstOrFail();
        $items = $meeting->actionItems()->get();

        $this->assertStringContainsString("# Subida por partes lista\n\nSe revisó la subida y quedó aprobada.", $note->body);
        $this->assertStringContainsString('- Frederick: Probar la subida en S3 (2026-12-31)', $note->body);
        $this->assertSame(['La subida funciona'], $insights->key_points);
        $this->assertNull($insights->key_questions[0]['answer']);
        $this->assertSame(12000, $insights->key_questions[0]['at_ms']);
        $this->assertSame(['positive', 100], [$insights->sentiment, $insights->score]);
        $this->assertSame([30000, null, null], $items->pluck('at_ms')->all());
        $this->assertNull($items[1]->due_at);

        $done = $this->graphQL('
            mutation($id: ID!) { updateMeetingActionItem(id: $id, is_done: true) { id is_done owner } }
        ', ['id' => $items[0]->getId()])->assertSuccessful()->json('data.updateMeetingActionItem');
        $this->assertSame([true, 'Frederick'], [$done['is_done'], $done['owner']]);
        new UpdateMeetingActionItemAction($items[1], ['owner' => 'Ana'])->execute();

        $second = $this->report([
            ['text' => 'Avisar al cliente hoy', 'owner' => 'Luis'],
            ['text' => 'Probar la subida en S3.', 'owner' => 'Otro'],
            ['text' => 'Escribir la guía'],
        ]);
        new GenerateMeetingNotesAction($this->transcript($meeting), $this->agentAnswering($second))->execute();
        $after = $meeting->actionItems()->get();

        $this->assertSame(
            ['Avisar al cliente', 'Probar la subida en S3.', 'Escribir la guía'],
            $after->pluck('text')->all()
        );
        $this->assertSame([$items[1]->getId(), $items[0]->getId()], $after->take(2)->pluck('id')->all());
        $this->assertSame('Ana', $after[0]->owner);
        $this->assertTrue($after[1]->is_done);
        $this->assertSame(1, $meeting->insights()->count());

        $read = $this->graphQL('
            query($id: Mixed!) {
                meetings(where: { column: ID, operator: EQ, value: $id }) {
                    data { insights { headline key_questions { question answer at_ms } action_items { text is_done } } }
                }
            }
        ', ['id' => $meeting->getId()])->assertSuccessful()->json('data.meetings.data.0.insights');
        $this->assertSame('Subida por partes lista', $read['headline']);
        $this->assertNull($read['key_questions'][0]['answer']);
        $this->assertCount(3, $read['action_items']);
    }

    public function testANoteRewrittenAsProseDoesNotKeepTheReportOfTheOlderVersion(): void
    {
        $meeting = $this->meeting();
        new GenerateMeetingNotesAction($this->transcript($meeting), $this->agentAnswering($this->report([])))->execute();
        $this->assertSame(1, $meeting->insights()->count());

        $note = new GenerateMeetingNotesAction($this->transcript($meeting), $this->agentAnswering('## Resumen en prosa'))->execute();

        $this->assertSame('## Resumen en prosa', $note->body);
        $this->assertSame(0, $meeting->insights()->count());
    }
}
