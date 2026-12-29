<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\SaveMeetingInsightsAction;
use Kanvas\HumanResources\Meetings\Notes\Actions\SaveMeetingNoteAction;
use Kanvas\HumanResources\Meetings\Notes\DataTransferObject\MeetingNote as MeetingNoteData;
use Kanvas\HumanResources\Meetings\Notes\Enums\MeetingNoteKindEnum;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUploadPart;
use Kanvas\HumanResources\Meetings\Retention\Actions\PurgeExpiredMeetingRecordingsAction;
use Kanvas\HumanResources\Meetings\Retention\Actions\PurgeMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Retention\Jobs\DeleteMeetingFilesJob;
use Kanvas\HumanResources\Meetings\Retention\Support\MeetingFiles;
use Kanvas\HumanResources\Meetings\Sharing\Actions\ShareMeetingAction;
use Kanvas\HumanResources\Meetings\Sharing\DataTransferObject\MeetingShare as MeetingShareData;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\CreateMeetingTranscriptAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\StoreMeetingTranscriptSegmentsAction;
use Kanvas\HumanResources\Meetings\Transcripts\DataTransferObject\MeetingTranscript as MeetingTranscriptData;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class MeetingRetentionTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The tables that hold a meeting, with the column that names it.
     */
    private const array TABLES = [
        'meeting_recordings' => 'meetings_id',
        'meeting_recording_uploads' => 'meetings_id',
        'meeting_transcripts' => 'meetings_id',
        'meeting_notes' => 'meetings_id',
        'meeting_insights' => 'meetings_id',
        'meeting_action_items' => 'meetings_id',
        'meeting_deliveries' => 'meetings_id',
        'meeting_shares' => 'meetings_id',
    ];

    protected $connectionsToTransact = [null, 'hr', 'crm'];

    private Users $owner;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        // Also what keeps the two table-wide sweeps here off any real file: the disk is a scratch one.
        Storage::fake('local');
        $this->owner = auth()->user();
        $this->company = $this->owner->getCurrentCompany();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function ask(Users $as, string $query, array $variables = []): TestResponse
    {
        $this->actingAs($as, 'api');

        return $this->graphQL($query, $variables, [], [
            AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $this->company->branch->uuid,
        ]);
    }

    private function colleague(): Users
    {
        $user = $this->createUser();
        $this->company->associateUser($user, 1, $this->company->branch);
        $this->company->associateUserApp($user, app(Apps::class), 1);

        return $user;
    }

    private function meeting(string $title = 'Weekly sync', ?Companies $in = null): Meeting
    {
        return Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => ($in ?? $this->company)->getId(),
            'users_id' => $this->owner->getId(),
            'title' => $title,
        ]);
    }

    /**
     * A recording whose file is really on the disk, uploaded `$daysAgo` days ago.
     */
    private function record(Meeting $meeting, int $daysAgo = 0): MeetingRecording
    {
        $key = 'meetings/' . $meeting->apps_id . '/' . $meeting->companies_id . '/' . $meeting->uuid . '/audio.webm';
        Storage::disk('local')->put($key, 'audio of ' . $meeting->uuid);

        $recording = new AttachMeetingRecordingAction(
            MeetingRecordingData::from($meeting, [
                'storage_disk' => 'local',
                'storage_key' => $key,
                'mime_type' => 'audio/webm',
                'size_bytes' => 100,
                'sha256' => hash('sha256', $meeting->uuid),
            ]),
        )->execute();

        MeetingRecording::query()->whereKey($recording->getKey())->update(['uploaded_at' => now()->subDays($daysAgo)]);

        return $recording->refresh();
    }

    /**
     * An upload in parts with two part files on the disk, last touched `$hoursAgo` hours ago.
     */
    private function uploadInParts(
        Meeting $meeting,
        RecordingUploadStatusEnum $status = RecordingUploadStatusEnum::OPEN,
        int $hoursAgo = 0,
        ?int $lastPartHoursAgo = null,
    ): MeetingRecordingUpload {
        $upload = MeetingRecordingUpload::query()->create([
            'meetings_id' => $meeting->getId(),
            'storage_disk' => 'local',
            'mime_type' => 'audio/webm',
            'status' => $status->value,
        ]);

        foreach ([0, 1] as $index) {
            Storage::disk('local')->put($upload->partKey($index), 'part ' . $index);
            $part = MeetingRecordingUploadPart::query()->create([
                'meeting_recording_uploads_id' => $upload->getId(),
                'part_index' => $index,
                'size_bytes' => 6,
                'sha256' => hash('sha256', 'part ' . $index),
            ]);
            MeetingRecordingUploadPart::query()->whereKey($part->getKey())->update([
                'created_at' => now()->subHours($lastPartHoursAgo ?? $hoursAgo),
            ]);
        }

        DB::connection('hr')->table('meeting_recording_uploads')->where('id', $upload->getId())->update([
            'updated_at' => now()->subHours($hoursAgo),
        ]);

        return $upload->refresh();
    }

    /**
     * A meeting with a row in every table that can hold one, and its files.
     */
    private function fullMeeting(string $title): Meeting
    {
        $meeting = $this->meeting($title);
        $this->record($meeting);
        $this->uploadInParts($meeting, RecordingUploadStatusEnum::FAILED);

        $transcript = new StoreMeetingTranscriptSegmentsAction(
            new CreateMeetingTranscriptAction(
                new MeetingTranscriptData($meeting, 'gemini', 'gemini-transcribe-1'),
            )->execute(),
            [
                ['text' => 'Welcome everybody.', 'speaker_label' => 'spk:0', 'start_ms' => 0, 'end_ms' => 4000],
                ['text' => 'We owe them the contract.', 'speaker_label' => 'spk:1', 'start_ms' => 5000, 'end_ms' => 9000],
            ],
        )->execute();

        new SaveMeetingInsightsAction($transcript, [
            'headline' => 'Contract review',
            'overview' => 'The team went over the account.',
            'key_points' => ['It renews in May'],
            'decisions' => [],
            'key_questions' => [],
            'chapters' => [],
            'action_items' => [['text' => 'Send the contract', 'owner' => 'Marta', 'due_at' => null, 'at_ms' => 5000]],
            'sentiment' => 'positive',
            'score' => 80,
        ])->execute();

        new SaveMeetingNoteAction(new MeetingNoteData($meeting, 'My own jottings', MeetingNoteKindEnum::MANUAL))->execute();
        new SaveMeetingNoteAction(
            new MeetingNoteData($meeting, 'The written report', MeetingNoteKindEnum::ENHANCED, $transcript),
        )->execute();

        MeetingDelivery::query()->create([
            'meetings_id' => $meeting->getId(),
            'target' => 'company_knowledge',
            'target_id' => 0,
            'status' => 'delivered',
            'reason' => 'Uploaded',
        ]);

        new ShareMeetingAction(MeetingShareData::from($meeting, ['email' => 'guest-' . $meeting->getId() . '@example.com']))->execute();

        return $meeting->refresh();
    }

    /**
     * @return array<string, int> rows per table for the meeting, the meeting itself included
     */
    private function rowsOf(Meeting $meeting, array $transcriptIds, array $uploadIds): array
    {
        $hr = DB::connection('hr');
        $counts = ['meetings' => $hr->table('meetings')->where('id', $meeting->getId())->count()];

        foreach (self::TABLES as $table => $column) {
            $counts[$table] = $hr->table($table)->where($column, $meeting->getId())->count();
        }

        foreach (['meeting_transcript_speakers', 'meeting_transcript_segments'] as $table) {
            $counts[$table] = $hr->table($table)->whereIn('meeting_transcripts_id', $transcriptIds)->count();
        }

        $counts['meeting_recording_upload_parts'] = $hr->table('meeting_recording_upload_parts')
            ->whereIn('meeting_recording_uploads_id', $uploadIds)
            ->count();

        return $counts;
    }

    private function deleteMeeting(Users $as, Meeting $meeting): TestResponse
    {
        return $this->ask($as, 'mutation($id: ID!) { deleteMeeting(id: $id) }', ['id' => $meeting->getId()]);
    }

    public function testDeletingAMeetingRemovesEveryRowAndFileAndLeavesAnotherMeetingAlone(): void
    {
        $doomed = $this->fullMeeting('To delete');
        $kept = $this->fullMeeting('To keep');
        $disk = Storage::disk('local');
        $ids = fn (Meeting $meeting): array => [
            $meeting->transcripts()->pluck('id')->all(),
            MeetingRecordingUpload::query()->where('meetings_id', $meeting->getId())->pluck('id')->all(),
        ];
        $doomedIds = $ids($doomed);
        $keptIds = $ids($kept);
        $doomedAudio = $doomed->recording->storage_key;
        $doomedParts = MeetingRecordingUpload::query()->where('meetings_id', $doomed->getId())->firstOrFail()->partsPath();
        $keptParts = MeetingRecordingUpload::query()->where('meetings_id', $kept->getId())->firstOrFail()->partsPath();
        $before = $this->rowsOf($kept, ...$keptIds);

        foreach ($this->rowsOf($doomed, ...$doomedIds) as $table => $count) {
            $this->assertGreaterThan(0, $count, 'The meeting to delete has no row in ' . $table);
        }
        $disk->assertExists($doomedAudio);
        $disk->assertExists($doomedParts . '/00000000');

        $this->deleteMeeting($this->owner, $doomed)->assertSuccessful()->assertJsonPath('data.deleteMeeting', true);

        foreach ($this->rowsOf($doomed, ...$doomedIds) as $table => $count) {
            $this->assertSame(0, $count, 'Rows of the deleted meeting are left in ' . $table);
        }
        $disk->assertMissing($doomedAudio);
        $this->assertSame([], $disk->allFiles($doomedParts));

        $this->assertSame($before, $this->rowsOf($kept, ...$keptIds));
        $disk->assertExists($kept->recording->storage_key);
        $this->assertCount(2, $disk->allFiles($keptParts));

        $this->deleteMeeting($this->owner, $doomed)
            ->assertGraphQLErrorMessage('No meeting found with ID ' . $doomed->getId());
    }

    public function testOnlyTheOwnerDeletesAMeeting(): void
    {
        $reader = $this->colleague();
        $meeting = $this->fullMeeting('Shared with a reader');
        new ShareMeetingAction(MeetingShareData::from($meeting, ['user_id' => $reader->getId()]))->execute();

        $this->assertNotNull(
            $this->ask($reader, '
                query($id: Mixed) {
                    meetings(scope: ALL, where: { column: ID, operator: EQ, value: $id }) { data { id } }
                }
            ', ['id' => $meeting->getId()])->assertSuccessful()->json('data.meetings.data.0'),
            'The reader does see the meeting'
        );

        $this->deleteMeeting($reader, $meeting)->assertGraphQLErrorMessage('No meeting found with ID ' . $meeting->getId());

        $this->assertTrue(Meeting::query()->whereKey($meeting->getId())->exists());
        $this->assertSame(1, $meeting->transcripts()->count());
        Storage::disk('local')->assertExists($meeting->recording->storage_key);
    }

    public function testDeletingAMeetingWhoseAudioWasPurgedOrThatHasNothingYetWorks(): void
    {
        $purged = $this->meeting('Purged');
        new PurgeMeetingRecordingAction($this->record($purged))->execute();
        $empty = $this->meeting('Nothing yet');

        $this->deleteMeeting($this->owner, $purged)->assertSuccessful()->assertJsonPath('data.deleteMeeting', true);
        $this->deleteMeeting($this->owner, $empty)->assertSuccessful()->assertJsonPath('data.deleteMeeting', true);

        $this->assertFalse(Meeting::query()->whereKey([$purged->getId(), $empty->getId()])->exists());
    }

    public function testAFileTheDiskRefusesToDeleteIsHandedToTheQueue(): void
    {
        Queue::fake([DeleteMeetingFilesJob::class]);
        $files = new MeetingFiles([['disk' => 'a-disk-that-is-not-configured', 'key' => 'meetings/x.webm']]);

        $files->deleteOrQueue();

        Queue::assertPushed(
            DeleteMeetingFilesJob::class,
            fn (DeleteMeetingFilesJob $job): bool => $job->files === $files->files && $job->directories === []
        );

        // Deleting what is already gone is not a failure: the retry can always finish.
        Queue::fake([DeleteMeetingFilesJob::class]);
        new MeetingFiles(
            [['disk' => 'local', 'key' => 'meetings/never-there.webm']],
            [['disk' => 'local', 'path' => 'meetings/never-there/parts']]
        )->deleteOrQueue();
        Queue::assertNothingPushed();
    }

    #[Group('serial')]
    public function testPurgingFollowsEachCompanysRetentionAndKeepsTheTranscriptAndNotes(): void
    {
        $setting = MeetingSettingEnum::RECORDING_RETENTION_DAYS->value;
        $shortCompany = Companies::factory()->create();
        $foreverCompany = Companies::factory()->create();

        $old = $this->fullMeeting('Forty days old');
        MeetingRecording::query()->where('meetings_id', $old->getId())->update(['uploaded_at' => now()->subDays(40)]);
        $recent = $this->meeting('Ten days old');
        $recentRecording = $this->record($recent, daysAgo: 10);
        $short = $this->meeting('Ten days old, short retention', $shortCompany);
        $shortRecording = $this->record($short, daysAgo: 10);
        $forever = $this->meeting('Four hundred days old, no retention', $foreverCompany);
        $foreverRecording = $this->record($forever, daysAgo: 400);
        $disk = Storage::disk('local');

        $this->company->set($setting, 30);
        $shortCompany->set($setting, 7);

        try {
            $this->assertSame(30, PurgeExpiredMeetingRecordingsAction::retentionDays($this->company));
            $this->assertNull(PurgeExpiredMeetingRecordingsAction::retentionDays($foreverCompany));

            $this->artisan('kanvas:meeting:purge-recordings')->assertSuccessful();

            $oldRecording = $old->recording()->firstOrFail();
            $this->assertNotNull($oldRecording->purged_at);
            $disk->assertMissing($oldRecording->storage_key);
            $this->assertSame(100, $oldRecording->size_bytes, 'The row stays, with what the audio was');

            $this->assertSame(1, $old->transcripts()->count());
            $this->assertSame(2, $old->latestTranscript->segments()->count());
            $this->assertSame(2, $old->notes()->count());
            $this->assertNotNull($old->insights()->first());
            $this->assertSame(1, $old->actionItems()->count());

            $this->assertNull($recentRecording->refresh()->purged_at, 'Younger than its company keeps audio for');
            $disk->assertExists($recentRecording->storage_key);

            $this->assertNotNull($shortRecording->refresh()->purged_at, 'Its company keeps audio a week');
            $disk->assertMissing($shortRecording->storage_key);

            $this->assertNull($foreverRecording->refresh()->purged_at, 'A company that set nothing keeps everything');
            $disk->assertExists($foreverRecording->storage_key);

            // A second run finds nothing left to do and stamps nothing again.
            $purgedAt = $oldRecording->purged_at;
            Carbon::setTestNow(now()->addDay());
            $this->artisan('kanvas:meeting:purge-recordings')->assertSuccessful();
            $this->assertEquals($purgedAt, $oldRecording->refresh()->purged_at);

            foreach ([0, '0', -5, 'soon'] as $keepsForever) {
                $shortCompany->set($setting, $keepsForever);
                $this->assertNull(PurgeExpiredMeetingRecordingsAction::retentionDays($shortCompany));
            }
        } finally {
            $this->company->del($setting);
            $shortCompany->del($setting);
        }
    }

    public function testAPurgeThatFindsTheFileAlreadyGoneStillStampsTheRow(): void
    {
        $recording = $this->record($this->meeting(), daysAgo: 40);
        Storage::disk('local')->delete($recording->storage_key);

        $this->assertTrue(new PurgeMeetingRecordingAction($recording)->execute());
        $this->assertNotNull($recording->refresh()->purged_at);
        $this->assertFalse(new PurgeMeetingRecordingAction($recording)->execute(), 'Purged once');
    }

    public function testUploadsNobodyCompletedArePurgedAndLiveOnesAreKept(): void
    {
        $open = RecordingUploadStatusEnum::OPEN;
        $stale = $this->uploadInParts($this->meeting('Abandoned'), $open, hoursAgo: 72);
        $staleFailed = $this->uploadInParts($this->meeting('Failed and left'), RecordingUploadStatusEnum::FAILED, hoursAgo: 72);
        $fresh = $this->uploadInParts($this->meeting('Still recording'), $open, hoursAgo: 2);
        $stillSending = $this->uploadInParts($this->meeting('A part an hour ago'), $open, hoursAgo: 72, lastPartHoursAgo: 1);
        $joining = $this->uploadInParts($this->meeting('Being joined'), RecordingUploadStatusEnum::ASSEMBLING, hoursAgo: 72);
        $joined = $this->uploadInParts($this->meeting('Joined'), RecordingUploadStatusEnum::COMPLETED, hoursAgo: 72);
        $disk = Storage::disk('local');
        $paths = fn (MeetingRecordingUpload $upload): string => $upload->partsPath();
        $stalePath = $paths($stale);
        $staleFailedPath = $paths($staleFailed);
        $abandoned = $stale->meeting;

        $this->artisan('kanvas:meeting:purge-stale-uploads')->assertSuccessful();

        foreach ([[$stale, $stalePath], [$staleFailed, $staleFailedPath]] as [$upload, $path]) {
            $this->assertFalse(MeetingRecordingUpload::query()->whereKey($upload->getId())->exists());
            $this->assertSame(
                0,
                MeetingRecordingUploadPart::query()->where('meeting_recording_uploads_id', $upload->getId())->count()
            );
            $this->assertSame([], $disk->allFiles($path));
        }

        foreach ([$fresh, $stillSending, $joining, $joined] as $upload) {
            $this->assertTrue(
                MeetingRecordingUpload::query()->whereKey($upload->getId())->exists(),
                'Upload of "' . $upload->meeting->title . '" was purged'
            );
            $this->assertSame(2, $upload->parts()->count());
            $this->assertCount(2, $disk->allFiles($paths($upload)));
        }

        $this->assertTrue(Meeting::query()->whereKey($abandoned->getId())->exists(), 'The meeting itself stays');

        // The window is the command's to narrow: two hours old is stale at one hour.
        $this->artisan('kanvas:meeting:purge-stale-uploads', ['--hours' => 1])->assertSuccessful();
        $this->assertFalse(MeetingRecordingUpload::query()->whereKey($fresh->getId())->exists());
        $this->assertTrue(MeetingRecordingUpload::query()->whereKey($joining->getId())->exists());
        $this->assertTrue(MeetingRecordingUpload::query()->whereKey($joined->getId())->exists());
    }

    public function testTheConfirmationThatParticipantsWereToldIsRecordedOnceWithWhoGaveIt(): void
    {
        Carbon::setTestNow('2026-11-14 10:00:00');
        $created = $this->ask($this->owner, '
            mutation($input: MeetingInput!) {
                createMeeting(input: $input) { id participants_notified_at participants_notified_by { id } }
            }
        ', ['input' => ['uuid' => (string) Str::uuid(), 'title' => 'Not said yet']])
            ->assertSuccessful()
            ->json('data.createMeeting');

        $this->assertNull($created['participants_notified_at']);
        $this->assertNull($created['participants_notified_by']);

        $update = 'mutation($id: ID!, $input: UpdateMeetingInput!) {
            updateMeeting(id: $id, input: $input) { title participants_notified_at participants_notified_by { id } }
        }';

        $unsaid = $this->ask($this->owner, $update, ['id' => $created['id'], 'input' => ['participants_notified' => false]])
            ->assertSuccessful()
            ->json('data.updateMeeting');
        $this->assertNull($unsaid['participants_notified_at']);

        $said = $this->ask($this->owner, $update, ['id' => $created['id'], 'input' => ['participants_notified' => true]])
            ->assertSuccessful()
            ->json('data.updateMeeting');
        $this->assertSame('2026-11-14 10:00:00', $said['participants_notified_at']);
        $this->assertSame((string) $this->owner->getId(), $said['participants_notified_by']['id']);

        // Neither a later update, with false or without the field, nor a second confirmation moves it.
        Carbon::setTestNow('2026-11-15 12:00:00');

        foreach ([['participants_notified' => false], ['title' => 'Renamed'], ['participants_notified' => true]] as $input) {
            $again = $this->ask($this->owner, $update, ['id' => $created['id'], 'input' => $input])
                ->assertSuccessful()
                ->json('data.updateMeeting');
            $this->assertSame('2026-11-14 10:00:00', $again['participants_notified_at']);
            $this->assertSame((string) $this->owner->getId(), $again['participants_notified_by']['id']);
        }
        $this->assertSame('Renamed', $again['title']);

        $confirmed = $this->ask($this->owner, '
            mutation($id: ID!) { confirmMeetingParticipantsNotified(meeting_id: $id) { participants_notified_at } }
        ', ['id' => $created['id']])->assertSuccessful()->json('data.confirmMeetingParticipantsNotified');
        $this->assertSame('2026-11-14 10:00:00', $confirmed['participants_notified_at']);
    }

    public function testTheConfirmationIsTheActingUsersAndOnlyTheOwnerGivesIt(): void
    {
        Carbon::setTestNow('2026-11-14 10:00:00');
        $reader = $this->colleague();
        $confirm = 'mutation($id: ID!) {
            confirmMeetingParticipantsNotified(meeting_id: $id) { participants_notified_at participants_notified_by { id } }
        }';

        $onCreate = $this->ask($this->owner, '
            mutation($input: MeetingInput!) {
                createMeeting(input: $input) { id participants_notified_at participants_notified_by { id } }
            }
        ', ['input' => ['uuid' => (string) Str::uuid(), 'title' => 'Said at the start', 'participants_notified' => true]])
            ->assertSuccessful()
            ->json('data.createMeeting');
        $this->assertSame('2026-11-14 10:00:00', $onCreate['participants_notified_at']);
        $this->assertSame((string) $this->owner->getId(), $onCreate['participants_notified_by']['id']);

        $meeting = $this->meeting('Shared with a reader');
        new ShareMeetingAction(MeetingShareData::from($meeting, ['user_id' => $reader->getId()]))->execute();

        $this->ask($reader, $confirm, ['id' => $meeting->getId()])
            ->assertGraphQLErrorMessage('No meeting found with ID ' . $meeting->getId());
        $this->assertNull($meeting->refresh()->participants_notified_at);

        $byOwner = $this->ask($this->owner, $confirm, ['id' => $meeting->getId()])
            ->assertSuccessful()
            ->json('data.confirmMeetingParticipantsNotified');
        $this->assertSame((string) $this->owner->getId(), $byOwner['participants_notified_by']['id']);
        $this->assertSame($this->owner->getId(), (int) $meeting->refresh()->participants_notified_by);

        // No input names the person: the schema has no field for it.
        $refused = $this->ask($this->owner, '
            mutation($id: ID!) { updateMeeting(id: $id, input: { participants_notified_by: 1 }) { id } }
        ', ['id' => $meeting->getId()]);
        $this->assertStringContainsString('participants_notified_by', (string) $refused->json('errors.0.message'));
    }
}
