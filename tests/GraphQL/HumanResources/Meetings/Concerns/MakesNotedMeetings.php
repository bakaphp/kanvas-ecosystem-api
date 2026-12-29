<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Agents\MeetingNotesAgent;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\CreateMeetingTranscriptAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\StoreMeetingTranscriptSegmentsAction;
use Kanvas\HumanResources\Meetings\Transcripts\DataTransferObject\MeetingTranscript as MeetingTranscriptData;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\Users\Models\Users;
use NeuronAI\Providers\AIProviderInterface;
use Tests\Stubs\Intelligence\FakeNeuronProvider;

/**
 * A meeting at each step of its pipeline, with a notes agent that answers a fixed report.
 */
trait MakesNotedMeetings
{
    protected const string SPOKEN = 'La subida por partes ya funciona.';

    protected function owner(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }

    protected function freshCompany(): Companies
    {
        $company = Companies::factory()->create();
        $company->associateUserApp($this->owner(), app(Apps::class), 1);

        return $company;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function newMeeting(?Companies $company = null, array $attributes = []): Meeting
    {
        return Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => ($company ?? $this->owner()->getCurrentCompany())->getId(),
            'users_id' => $this->owner()->getId(),
            'title' => 'Quillbrook weekly',
            'started_at' => '2026-11-14 10:00:00',
            ...$attributes,
        ])->refresh();
    }

    protected function attachRecording(Meeting $meeting): void
    {
        new AttachMeetingRecordingAction(
            MeetingRecordingData::from($meeting, [
                'storage_key' => 'meetings/' . $meeting->uuid . '/audio.webm',
                'mime_type' => 'audio/webm',
                'size_bytes' => 1000,
                'sha256' => hash('sha256', $meeting->uuid),
            ]),
        )->execute();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function recordedMeeting(?Companies $company = null, array $attributes = []): Meeting
    {
        $meeting = $this->newMeeting($company, $attributes);
        $this->attachRecording($meeting);

        return $meeting;
    }

    protected function pendingTranscript(Meeting $meeting): MeetingTranscript
    {
        return new CreateMeetingTranscriptAction(
            new MeetingTranscriptData($meeting, 'gemini', 'gemini-transcribe-1'),
        )->execute();
    }

    protected function completedTranscript(Meeting $meeting): MeetingTranscript
    {
        return new StoreMeetingTranscriptSegmentsAction($this->pendingTranscript($meeting), [
            ['text' => self::SPOKEN, 'speaker_label' => 'spk:0', 'source_key' => 'full'],
            ['text' => 'Entonces se despliega el viernes.', 'speaker_label' => 'spk:1', 'source_key' => 'full'],
        ])->execute();
    }

    /**
     * @param list<string> $actionItems
     */
    protected function report(array $actionItems = ['Probar la subida en S3']): string
    {
        return (string) json_encode([
            'headline' => 'Subida por partes lista',
            'overview' => 'Se revisó la subida y quedó aprobada.',
            'key_points' => ['La subida funciona'],
            'decisions' => ['Se despliega el viernes'],
            'key_questions' => [],
            'chapters' => [],
            'action_items' => array_map(static fn (string $text): array => ['text' => $text], $actionItems),
        ]);
    }

    protected function notesAgent(?AIProviderInterface $provider = null): MeetingNotesAgent
    {
        return new MeetingNotesAgent()->runWith($provider ?? new FakeNeuronProvider($this->report()), 'fake');
    }
}
