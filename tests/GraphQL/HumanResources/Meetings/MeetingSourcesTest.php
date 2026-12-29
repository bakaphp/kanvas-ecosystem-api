<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Jobs\GenerateMeetingNotesJob;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AssembleMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\CompleteMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\StartMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\StoreMeetingRecordingUploadPartAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\UploadMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingContainerEnum;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Exceptions\UnsupportedRecordingFormatException;
use Kanvas\HumanResources\Meetings\Recordings\Jobs\AssembleMeetingRecordingJob;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\TranscribeMeetingAction;
use Kanvas\HumanResources\Meetings\Transcripts\Agents\TranscriptAgent;
use Kanvas\HumanResources\Meetings\Transcripts\Jobs\TranscribeMeetingJob;
use Kanvas\HumanResources\Meetings\Transcripts\Services\RecordingAudioService;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\GraphQL\HumanResources\Meetings\Concerns\MakesRecordingFiles;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;

class MeetingSourcesTest extends TestCase
{
    use DatabaseTransactions;
    use MakesRecordingFiles;

    protected $connectionsToTransact = [null, 'hr', 'intelligence'];

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = (string) config('filesystems.default');
        Storage::fake($this->disk);
        Bus::fake([AssembleMeetingRecordingJob::class, TranscribeMeetingJob::class, GenerateMeetingNotesJob::class]);
    }

    private function meeting(): Meeting
    {
        return Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'users_id' => auth()->user()->getId(),
            'title' => 'Recorded elsewhere',
        ]);
    }

    /**
     * The client's file name says nothing true on purpose: no key and no demuxer may come from it.
     *
     * @param array<string, mixed> $input
     */
    private function upload(
        Meeting $meeting,
        string $bytes,
        string $mimeType,
        array $input = []
    ): MeetingRecording {
        return new UploadMeetingRecordingAction(
            $meeting,
            UploadedFile::fake()->createWithContent('holiday.exe', $bytes),
            ['sha256' => hash('sha256', $bytes), 'mime_type' => $mimeType, ...$input],
        )->execute();
    }

    private function refused(Meeting $meeting, string $bytes, string $mimeType): string
    {
        try {
            $this->upload($meeting, $bytes, $mimeType);
        } catch (UnsupportedRecordingFormatException $e) {
            $this->assertSame([], Storage::disk($this->disk)->allFiles(), 'A refused file was stored');
            $this->assertNull($meeting->recording()->first());

            return $e->getMessage();
        }

        $this->fail('A ' . $mimeType . ' upload that is not one was accepted');
    }

    /**
     * @return array<string, array{string, string, RecordingContainerEnum, list<string>}>
     */
    public static function uploadedFormats(): array
    {
        $mov = ['-protocol_whitelist', 'file', '-f', 'mov', '-enable_drefs', '0', '-use_absolute_path', '0'];

        return [
            'mp3' => ['mp3', 'audio/mpeg', RecordingContainerEnum::MP3, ['-protocol_whitelist', 'file', '-f', 'mp3']],
            'm4a' => ['m4a', 'audio/x-m4a', RecordingContainerEnum::MP4, $mov],
            'mp4, as Zoom and Teams export' => ['mp4', 'video/mp4', RecordingContainerEnum::MP4, $mov],
            'wav' => ['wav', 'audio/wav', RecordingContainerEnum::WAV, ['-protocol_whitelist', 'file', '-f', 'wav']],
            'ogg' => ['ogg', 'audio/ogg', RecordingContainerEnum::OGG, ['-protocol_whitelist', 'file', '-f', 'ogg']],
            'webm, as before' => [
                'webm',
                'audio/webm',
                RecordingContainerEnum::WEBM,
                ['-protocol_whitelist', 'file', '-f', 'matroska'],
            ],
        ];
    }

    /**
     * @param list<string> $pinnedTo
     */
    #[DataProvider('uploadedFormats')]
    public function testAnUploadedFileIsStoredByWhatItIsAndTranscribedWithItsOwnDemuxer(
        string $extension,
        string $mimeType,
        RecordingContainerEnum $container,
        array $pinnedTo
    ): void {
        $meeting = $this->meeting();
        $bytes = $this->recordingBytes($extension);

        $recording = $this->upload($meeting, $bytes, $mimeType);

        $this->assertSame($container, $recording->refresh()->container);
        $this->assertSame($pinnedTo, $container->inputOptions());
        $this->assertSame($mimeType, $recording->mime_type);
        $this->assertStringEndsWith('/' . hash('sha256', $bytes) . '.' . $container->value, $recording->storage_key);
        $this->assertSame([$recording->storage_key], Storage::disk($this->disk)->allFiles());
        Bus::assertDispatchedTimes(TranscribeMeetingJob::class, 1);

        $agent = new TranscriptAgent()->runWith(new FakeNeuronProvider((string) json_encode(['segments' => [
            ['speaker' => 'spk:0', 'text' => 'Recorded on another tool.', 'start_ms' => 0, 'end_ms' => 900],
        ]])), 'fake');
        $transcript = new TranscribeMeetingAction($meeting, $agent)->execute();

        $this->assertSame('completed', $transcript->status->value, (string) $transcript->error_code);
        $this->assertSame('Recorded on another tool.', $transcript->segments()->first()->text);
        $heard = array_values(array_filter(
            FakeNeuronProvider::$lastMessages[0]->getContentBlocks(),
            fn ($block) => $block instanceof AudioContent
        ));
        $this->assertCount(1, $heard);
        $this->assertSame(RecordingAudioService::CHUNK_MIME_TYPE, $heard[0]->mediaType);
    }

    public function testAFileThatIsNotWhatItsMimeTypeSaysIsRefusedBeforeAnythingIsStoredOrQueued(): void
    {
        $meeting = $this->meeting();

        $this->assertSame(
            'The recording is a mp3 file, not the audio/webm it was sent as',
            $this->refused($meeting, $this->recordingBytes('mp3'), 'audio/webm')
        );
        $this->assertSame(
            'The recording is a webm file, not the video/mp4 it was sent as',
            $this->refused($meeting, $this->recordingBytes('webm'), 'video/mp4')
        );
        $this->assertSame(
            'The recording is a wav file, not the audio/mpeg it was sent as',
            $this->refused($meeting, $this->recordingBytes('wav'), 'audio/mpeg')
        );

        Bus::assertNotDispatched(TranscribeMeetingJob::class);
    }

    public function testAContainerOutsideTheListIsRefusedWhateverItClaims(): void
    {
        $meeting = $this->meeting();
        $notARecording = 'The recording is not a WebM, MP4/M4A, MP3, WAV or Ogg file';

        // AAC in ADTS shares the MP3 sync word; its layer bits tell it apart.
        $this->assertSame($notARecording, $this->refused($meeting, $this->recordingBytes('aac'), 'audio/mpeg'));
        $this->assertSame($notARecording, $this->refused($meeting, '#EXTM3U' . "\n" . 'file:///etc/passwd', 'audio/mpeg'));
        $this->assertSame($notARecording, $this->refused($meeting, 'ffconcat version 1.0', 'audio/webm'));

        // The right first bytes and nothing behind them: the demuxer named by those bytes says no.
        $this->assertSame(
            'The recording could not be read as mp3 audio',
            $this->refused($meeting, 'ID3' . str_repeat('not audio at all ', 400), 'audio/mpeg')
        );
        $this->assertSame(
            'The recording could not be read as mp4 audio',
            $this->refused($meeting, "\x00\x00\x00\x1Cftypisom" . str_repeat("\x00", 4000), 'video/mp4')
        );
        $this->assertSame(
            'The recording could not be read as webm audio',
            $this->refused($meeting, "\x1A\x45\xDF\xA3" . str_repeat('A', 4000), 'audio/webm')
        );

        Bus::assertNotDispatched(TranscribeMeetingJob::class);
    }

    public function testFfmpegOpensARecordingOnlyAsTheContainerStoredForIt(): void
    {
        $meeting = $this->meeting();
        $recording = $this->upload($meeting, $this->recordingBytes('mp3'), 'audio/mpeg');
        $workDir = sys_get_temp_dir() . '/meeting-sources-' . Str::random(8);

        $this->assertCount(1, new RecordingAudioService()->chunks($recording, $workDir));

        // The row decides the demuxer, not what ffmpeg could guess from the bytes: told the file
        // is WAV, it does not fall back to reading the MP3 it really is.
        $recording->container = RecordingContainerEnum::WAV;

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The recording could not be read as audio');
        new RecordingAudioService()->chunks($recording, $workDir . '-as-wav');
    }

    public function testNamedChannelsAreCutApartInTheNewFormatsAndAMonoFileIsReadAsOneMix(): void
    {
        $channelMap = ['channel_map' => ['0' => 'system', '1' => 'microphone']];
        $stereo = $this->upload(
            $this->meeting(),
            $this->recordingBytes('m4a', 2),
            'audio/mp4',
            $channelMap
        );
        $mono = $this->upload(
            $this->meeting(),
            $this->recordingBytes('mp3'),
            'audio/mpeg',
            $channelMap
        );
        $workDir = sys_get_temp_dir() . '/meeting-sources-' . Str::random(8);

        $perChannel = new RecordingAudioService()->chunks($stereo, $workDir . '-stereo');
        $mix = new RecordingAudioService()->chunks($mono, $workDir . '-mono');

        $this->assertSame([0, 1], array_column($perChannel, 'channel'));
        $this->assertSame([null], array_column($mix, 'channel'));
    }

    public function testARecordingInPartsIsCheckedAtItsFirstPartAndAgainWhenItIsJoined(): void
    {
        $bytes = $this->recordingBytes('m4a');
        [$head, $tail] = str_split($bytes, intdiv(strlen($bytes), 2) + 1);
        $meeting = $this->meeting();
        $upload = new StartMeetingRecordingUploadAction($meeting, 'audio/mp4')->execute();

        try {
            $this->sendPart($upload, 0, $this->recordingBytes('webm'));
            $this->fail('A first part of another container was stored');
        } catch (UnsupportedRecordingFormatException $e) {
            $this->assertSame('The recording is a webm file, not the audio/mp4 it was sent as', $e->getMessage());
            $this->assertSame(0, $upload->partsReceived());
        }

        $this->sendPart($upload, 1, $tail);
        $this->sendPart($upload, 0, $head);
        new CompleteMeetingRecordingUploadAction($upload, 2)->execute();
        $recording = new AssembleMeetingRecordingUploadAction($upload)->execute();

        $this->assertSame(RecordingContainerEnum::MP4, $recording->refresh()->container);
        $this->assertStringEndsWith('.mp4', $recording->storage_key);
        $this->assertSame($bytes, Storage::disk($this->disk)->get($recording->storage_key));
        Bus::assertDispatchedTimes(TranscribeMeetingJob::class, 1);
    }

    public function testAJoinedFileThatIsNotARecordingFailsTheUploadOnceAndQueuesNoTranscript(): void
    {
        $meeting = $this->meeting();
        $upload = new StartMeetingRecordingUploadAction($meeting, 'video/mp4')->execute();
        $this->sendPart($upload, 0, "\x00\x00\x00\x1Cftypisom" . str_repeat("\x00", 4000));
        new CompleteMeetingRecordingUploadAction($upload, 1)->execute();

        $job = new AssembleMeetingRecordingJob($upload)->withFakeQueueInteractions();
        $job->handle();

        $job->assertFailed();
        $job->assertNotReleased();
        $upload->refresh();
        $this->assertSame(RecordingUploadStatusEnum::FAILED, $upload->status);
        $this->assertSame('unsupported_recording_format', $upload->error_code);
        $this->assertNull($meeting->recording()->first());
        $this->assertSame('awaiting_upload', $meeting->refresh()->status->value);
        $this->assertSame([$upload->partKey(0)], Storage::disk($this->disk)->allFiles());
        Bus::assertNotDispatched(TranscribeMeetingJob::class);

        // The job's own failure hook must not overwrite the reason with the generic one.
        $job->failed(null);
        $this->assertSame('unsupported_recording_format', $upload->refresh()->error_code);
    }

    private function sendPart(MeetingRecordingUpload $upload, int $index, string $content): void
    {
        new StoreMeetingRecordingUploadPartAction(
            $upload,
            $index,
            UploadedFile::fake()->createWithContent('part.bin', $content),
            hash('sha256', $content),
        )->execute();
    }

    public function testAMeetingSaysWhereItsRecordingCameFromAndTheListFiltersByIt(): void
    {
        $create = fn (string $title, ?string $source): array => $this->graphQL('
            mutation($input: MeetingInput!) { createMeeting(input: $input) { id source } }
        ', ['input' => ['uuid' => (string) Str::uuid(), 'title' => $title, ...($source ? ['source' => $source] : [])]])
            ->assertSuccessful()
            ->json('data.createMeeting');

        $recorded = $create('Recorded by the extension', null);
        $zoom = $create('Exported from Zoom', 'ZOOM');
        $teams = $create('Exported from Teams', 'TEAMS');
        $file = $create('A voice memo', 'UPLOAD');

        $this->assertSame(['EXTENSION', 'ZOOM', 'TEAMS', 'UPLOAD'], array_column([$recorded, $zoom, $teams, $file], 'source'));
        $this->assertSame('zoom', Meeting::query()->findOrFail($zoom['id'])->source->value);

        $listed = fn (string $source): array => $this->graphQL('
            query($source: Mixed) {
                meetings(first: 100, where: { column: SOURCE, operator: EQ, value: $source }) { data { id source } }
            }
        ', ['source' => $source])->assertSuccessful()->json('data.meetings.data');

        $this->assertSame([['id' => $zoom['id'], 'source' => 'ZOOM']], $listed('zoom'));
        $this->assertContains($recorded['id'], array_column($listed('extension'), 'id'));
        $this->assertNotContains($zoom['id'], array_column($listed('extension'), 'id'));

        $this->graphQL('
            mutation($input: MeetingInput!) { createMeeting(input: $input) { id } }
        ', ['input' => ['uuid' => (string) Str::uuid(), 'title' => 'From nowhere', 'source' => 'WEBEX']])
            ->assertGraphQLErrorMessage('Variable "$input" got invalid value "WEBEX" at "input.source"; '
                . 'Value "WEBEX" does not exist in "MeetingSource" enum.');
    }
}
