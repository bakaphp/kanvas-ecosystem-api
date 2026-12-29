<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AssembleMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\CompleteMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\StartMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\StoreMeetingRecordingUploadPartAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\UploadMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Exceptions\UnsupportedRecordingFormatException;
use Kanvas\HumanResources\Meetings\Recordings\Jobs\AssembleMeetingRecordingJob;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Transcripts\Jobs\TranscribeMeetingJob;
use RuntimeException;
use Tests\GraphQL\HumanResources\Meetings\Concerns\MakesRecordingFiles;
use Tests\TestCase;

class MeetingRecordingUploadTest extends TestCase
{
    use DatabaseTransactions;
    use MakesRecordingFiles;

    protected $connectionsToTransact = [null, 'hr'];

    private string $disk;

    /**
     * The part that opens every upload here: a whole, real WebM. An upload is refused unless its
     * bytes are the container it named, and the bytes sent after it ('BBBB') only trail the file.
     */
    private string $first;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = (string) config('filesystems.default');
        Storage::fake($this->disk);
        Bus::fake([AssembleMeetingRecordingJob::class, TranscribeMeetingJob::class]);
        $this->first = $this->recordingBytes();
    }

    private function meeting(?int $usersId = null): Meeting
    {
        return Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'users_id' => $usersId ?? auth()->user()->getId(),
            'title' => 'Streamed meeting',
        ]);
    }

    private function start(Meeting $meeting): MeetingRecordingUpload
    {
        return new StartMeetingRecordingUploadAction($meeting, 'video/webm')->execute();
    }

    private function sendPart(MeetingRecordingUpload $upload, int $index, string $content, ?string $sha256 = null): void
    {
        new StoreMeetingRecordingUploadPartAction(
            $upload,
            $index,
            UploadedFile::fake()->createWithContent('part.webm', $content),
            $sha256 ?? hash('sha256', $content),
        )->execute();
    }

    public function testPartsSentOutOfOrderAreJoinedInOrderIntoTheMeetingsRecording(): void
    {
        $meeting = $this->meeting();
        $upload = $this->start($meeting);

        $this->sendPart($upload, 1, 'BBBB');
        $this->sendPart($upload, 0, $this->first);
        $this->sendPart($upload, 2, 'CC');

        new CompleteMeetingRecordingUploadAction($upload, 3, 61000)->execute();
        Bus::assertDispatched(AssembleMeetingRecordingJob::class);
        $this->assertSame(RecordingUploadStatusEnum::ASSEMBLING, $upload->refresh()->status);

        $recording = new AssembleMeetingRecordingUploadAction($upload)->execute();

        $this->assertSame($this->first . 'BBBBCC', Storage::disk($this->disk)->get($recording->storage_key));
        $this->assertSame(hash('sha256', $this->first . 'BBBBCC'), $recording->sha256);
        $this->assertSame(strlen($this->first) + 6, $recording->size_bytes);
        $this->assertSame('video/webm', $recording->mime_type);
        $this->assertEquals(61000, $recording->duration_ms);
        $this->assertSame('uploaded', $meeting->refresh()->status->value);
        $this->assertSame(RecordingUploadStatusEnum::COMPLETED, $upload->refresh()->status);
        $this->assertSame([$recording->storage_key], Storage::disk($this->disk)->allFiles());
        Bus::assertDispatched(TranscribeMeetingJob::class);
    }

    public function testCompletingIsRefusedWhileAPartIsMissing(): void
    {
        $upload = $this->start($this->meeting());

        $this->sendPart($upload, 0, $this->first);
        $this->sendPart($upload, 2, 'CC');

        try {
            new CompleteMeetingRecordingUploadAction($upload, 3)->execute();
            $this->fail('An upload with a missing part was completed');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2 of 3 parts arrived', $e->getMessage());
        }

        $this->assertSame(RecordingUploadStatusEnum::OPEN, $upload->refresh()->status);
        Bus::assertNotDispatched(AssembleMeetingRecordingJob::class);
    }

    public function testAPartSentAgainIsARetryAndOtherBytesForItAreRefused(): void
    {
        $upload = $this->start($this->meeting());

        $this->sendPart($upload, 0, $this->first);
        $this->sendPart($upload, 0, $this->first);
        $this->assertSame(1, $upload->partsReceived());
        $this->assertSame(strlen($this->first), $upload->sizeBytes());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Part 0 was already uploaded with other content');
        $this->sendPart($upload, 0, 'ZZZZ');
    }

    public function testAPartThatDoesNotMatchItsSha256IsNotStored(): void
    {
        $upload = $this->start($this->meeting());

        try {
            $this->sendPart($upload, 0, $this->first, hash('sha256', 'other bytes'));
            $this->fail('A part with the wrong sha256 was stored');
        } catch (ValidationException $e) {
            $this->assertSame('The uploaded part does not match its sha256', $e->getMessage());
        }

        $this->assertSame(0, $upload->partsReceived());
        $this->assertSame([], Storage::disk($this->disk)->allFiles());
    }

    public function testStartingAgainAnswersWithTheSameUploadAndWhatAlreadyArrived(): void
    {
        $meeting = $this->meeting();
        $upload = $this->start($meeting);
        $this->sendPart($upload, 0, $this->first);

        $again = $this->graphQL('
            mutation($meetingId: ID!) {
                startMeetingRecordingUpload(meeting_id: $meetingId, mime_type: "video/webm") {
                    id status parts_received size_bytes
                }
            }
        ', ['meetingId' => $meeting->getId()])->assertSuccessful()->json('data.startMeetingRecordingUpload');

        $this->assertSame((string) $upload->getId(), $again['id']);
        $this->assertSame('OPEN', $again['status']);
        $this->assertSame(1, $again['parts_received']);
        $this->assertEquals(strlen($this->first), $again['size_bytes']);
    }

    public function testAnUploadStartedUnderTheWrongTypeOrRefusedForItsFormatIsReplacedByStartingAgain(): void
    {
        $meeting = $this->meeting();
        $wrongType = $this->start($meeting);

        $mp4 = new StartMeetingRecordingUploadAction($meeting, 'audio/mp4')->execute();

        $this->assertNotSame($wrongType->getId(), $mp4->getId());
        $this->assertNull(MeetingRecordingUpload::query()->find($wrongType->getId()));

        $mp4->update([
            'status' => RecordingUploadStatusEnum::FAILED,
            'error_code' => UnsupportedRecordingFormatException::ERROR_CODE,
        ]);
        $again = new StartMeetingRecordingUploadAction($meeting, 'audio/mp4')->execute();

        $this->assertNotSame($mp4->getId(), $again->getId());
        $this->assertSame(RecordingUploadStatusEnum::OPEN, $again->status);

        // One that already took a part is the client's place in the upload: it is never thrown away.
        $webm = $this->start($this->meeting());
        $this->sendPart($webm, 0, $this->first);

        $this->expectExceptionMessage('already has an upload of another type');
        new StartMeetingRecordingUploadAction($webm->meeting, 'audio/mp4')->execute();
    }

    public function testACompletedUploadTakesNoMorePartsAndCompletingAgainChangesNothing(): void
    {
        $upload = $this->start($this->meeting());
        $this->sendPart($upload, 0, $this->first);
        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();
        $recording = new AssembleMeetingRecordingUploadAction($upload)->execute();

        $this->assertSame(
            RecordingUploadStatusEnum::COMPLETED,
            new CompleteMeetingRecordingUploadAction($upload->refresh(), 1)->execute()->status
        );
        $this->assertSame($recording->getId(), new AssembleMeetingRecordingUploadAction($upload)->execute()->getId());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This recording upload no longer takes parts');
        $this->sendPart($upload->refresh(), 1, 'BBBB');
    }

    public function testAFailedJoinKeepsThePartsAndCompletingAgainRetriesIt(): void
    {
        $upload = $this->start($this->meeting());
        $this->sendPart($upload, 0, $this->first);
        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();

        new AssembleMeetingRecordingJob($upload)->failed(null);
        $this->assertSame(RecordingUploadStatusEnum::FAILED, $upload->refresh()->status);
        $this->assertSame('assembly_failed', $upload->error_code);
        $this->assertSame(1, $upload->partsReceived());

        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();
        $this->assertSame(RecordingUploadStatusEnum::ASSEMBLING, $upload->refresh()->status);
        $this->assertNull($upload->error_code);
        $this->assertNotNull(new AssembleMeetingRecordingUploadAction($upload)->execute());
    }

    public function testAPartThatChangedInStorageFailsTheJoinAndSendingItAgainRepairsIt(): void
    {
        $upload = $this->start($this->meeting());

        $this->sendPart($upload, 0, $this->first);
        $this->sendPart($upload, 1, 'BBBB');
        new CompleteMeetingRecordingUploadAction($upload, 2)->execute();
        Storage::disk($this->disk)->put($upload->partKey(1), 'ZZZZ');

        try {
            new AssembleMeetingRecordingUploadAction($upload)->execute();
            $this->fail('A part with other bytes than its sha256 was joined');
        } catch (RuntimeException $e) {
            $this->assertSame('Part 1 changed in storage', $e->getMessage());
        }

        new AssembleMeetingRecordingJob($upload)->failed($e);
        $upload->refresh();
        $this->assertSame(RecordingUploadStatusEnum::FAILED, $upload->status);

        $this->sendPart($upload, 1, 'BBBB');
        new CompleteMeetingRecordingUploadAction($upload, 2)->execute();
        $recording = new AssembleMeetingRecordingUploadAction($upload)->execute();

        $this->assertSame($this->first . 'BBBB', Storage::disk($this->disk)->get($recording->storage_key));
    }

    public function testAPartThatArrivesAfterCompletingIsNotInTheFile(): void
    {
        $upload = $this->start($this->meeting());
        $stale = MeetingRecordingUpload::query()->findOrFail($upload->getId());

        $this->sendPart($upload, 0, $this->first);
        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();
        $this->sendPart($stale, 1, 'BBBB');

        $recording = new AssembleMeetingRecordingUploadAction($upload)->execute();

        $this->assertSame($this->first, Storage::disk($this->disk)->get($recording->storage_key));
    }

    public function testCompletingWithAnImpossibleNumberOfPartsIsRefusedCheaply(): void
    {
        $upload = $this->start($this->meeting());
        $this->sendPart($upload, 0, $this->first);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The number of parts is not valid');
        new CompleteMeetingRecordingUploadAction($upload, 2147483647)->execute();
    }

    public function testAnEmptyPartIsRefused(): void
    {
        $upload = $this->start($this->meeting());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('A part cannot be empty');
        $this->sendPart($upload, 0, '');
    }

    public function testTheWholeFileIsRefusedWhileTheRecordingArrivesInParts(): void
    {
        $meeting = $this->meeting();
        $upload = $this->start($meeting);
        $this->sendPart($upload, 0, $this->first);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is receiving its recording in parts');
        new UploadMeetingRecordingAction(
            $meeting,
            UploadedFile::fake()->createWithContent('meeting.webm', 'WHOLE'),
            ['sha256' => hash('sha256', 'WHOLE'), 'mime_type' => 'video/webm'],
        )->execute();
    }

    public function testAJoinHeldByAnotherWorkerIsLeftForLater(): void
    {
        $upload = $this->start($this->meeting());
        $this->sendPart($upload, 0, $this->first);
        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();

        $lock = Cache::lock('meeting-recording-assemble:' . $upload->getId(), 60);
        $this->assertTrue($lock->get());

        try {
            $this->assertNull(new AssembleMeetingRecordingUploadAction($upload)->execute());
        } finally {
            $lock->release();
        }

        $this->assertSame(RecordingUploadStatusEnum::ASSEMBLING, $upload->refresh()->status);
        $this->assertNotNull(new AssembleMeetingRecordingUploadAction($upload)->execute());
    }

    public function testARecordingOverTheSizeLimitIsRefused(): void
    {
        config(['meetings.recording_upload.max_bytes' => strlen($this->first) + 2]);
        $upload = $this->start($this->meeting());
        $this->sendPart($upload, 0, $this->first);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This recording is larger than the limit');
        $this->sendPart($upload, 1, 'BBBB');
    }

    public function testTheUploadOfAnotherUsersMeetingIsOutOfReach(): void
    {
        $theirs = $this->start($this->meeting(auth()->user()->getId() + 999999));
        $this->sendPart($theirs, 0, $this->first);

        $this->graphQL('
            mutation($id: ID!) {
                completeMeetingRecordingUpload(upload_id: $id, input: { parts: 1 }) { id }
            }
        ', ['id' => $theirs->getId()])->assertGraphQLErrorMessage('No recording upload found with ID ' . $theirs->getId());

        $this->graphQL('
            mutation($meetingId: ID!) {
                startMeetingRecordingUpload(meeting_id: $meetingId, mime_type: "video/webm") { id }
            }
        ', ['meetingId' => $theirs->meetings_id])->assertGraphQLErrorMessage('No meeting found with ID ' . $theirs->meetings_id);

        $this->assertSame(RecordingUploadStatusEnum::OPEN, $theirs->refresh()->status);
    }

    public function testAPartIsUploadedThroughGraphQL(): void
    {
        // multipartGraphQL file uploads hang with concurrent paratest workers (see FilesystemTest).
        if (getenv('TEST_TOKEN') !== false) {
            $this->markTestSkipped('Upload test skipped under paratest');
        }

        $upload = $this->start($this->meeting());

        $answer = $this->multipartGraphQL(
            [
                'query' => '
                    mutation($id: ID!, $file: Upload!, $sha256: String!) {
                        uploadMeetingRecordingPart(upload_id: $id, index: 0, file: $file, sha256: $sha256) {
                            parts_received size_bytes status
                        }
                    }
                ',
                'variables' => ['id' => $upload->getId(), 'file' => null, 'sha256' => hash('sha256', $this->first)],
            ],
            ['0' => ['variables.file']],
            ['0' => UploadedFile::fake()->createWithContent('part-0.webm', $this->first)],
        )->assertSuccessful()->json('data.uploadMeetingRecordingPart');

        $this->assertSame(['parts_received' => 1, 'size_bytes' => strlen($this->first), 'status' => 'OPEN'], $answer);
        $this->assertSame($this->first, Storage::disk($this->disk)->get($upload->partKey(0)));
    }

    public function testCompletingAgainQueuesATranscriptThatWasNeverQueued(): void
    {
        $upload = $this->start($this->meeting());
        $this->sendPart($upload, 0, $this->first);
        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();
        new AssembleMeetingRecordingUploadAction($upload)->execute();
        Bus::assertDispatchedTimes(TranscribeMeetingJob::class, 1);
        // The lost job's unique lock has run out: until then a second one is dropped as a duplicate.
        new UniqueLock(Cache::driver())->release(new TranscribeMeetingJob($upload->meeting));

        new CompleteMeetingRecordingUploadAction($upload->refresh(), 1)->execute();

        Bus::assertDispatchedTimes(TranscribeMeetingJob::class, 2);
    }
}
