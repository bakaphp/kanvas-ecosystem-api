<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use App\GraphQL\HumanResources\Queries\Meeting\MeetingRecordingQuery;
use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Services\RecordingPlaybackService;
use Kanvas\HumanResources\Meetings\Sharing\Actions\ShareMeetingAction;
use Kanvas\HumanResources\Meetings\Sharing\DataTransferObject\MeetingShare as MeetingShareData;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\TranscribeMeetingAction;
use Kanvas\Users\Models\Users;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

class MeetingPlaybackTest extends TestCase
{
    use DatabaseTransactions;

    private const string AUDIO = '0123456789abcdefghijklmnopqrstuvwxyz';

    protected $connectionsToTransact = [null, 'hr', 'crm'];

    private Users $owner;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function recordedMeeting(string $disk = 'local', string $mimeType = 'audio/webm'): Meeting
    {
        $meeting = Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'title' => 'Client call',
        ]);
        $key = 'meetings/' . $meeting->uuid . '/audio.webm';
        Storage::disk($disk)->put($key, self::AUDIO);

        new AttachMeetingRecordingAction(
            MeetingRecordingData::from($meeting, [
                'storage_disk' => $disk,
                'storage_key' => $key,
                'mime_type' => $mimeType,
                'size_bytes' => strlen(self::AUDIO),
                'sha256' => hash('sha256', self::AUDIO),
            ]),
        )->execute();

        return $meeting->refresh();
    }

    private function shareWith(Meeting $meeting, array $input): ?string
    {
        $share = new ShareMeetingAction(MeetingShareData::from($meeting, $input))->execute();

        return $share->issuedToken();
    }

    /**
     * What a reader is told about the recording, or null when the meeting is not listed for them.
     */
    private function recordingAsSeenBy(Users $user, Meeting $meeting): ?array
    {
        return $this->ask($user, '
            query($id: Mixed) {
                meetings(scope: ALL, where: { column: ID, operator: EQ, value: $id }) {
                    data { recording { id playback_url purged_at } }
                }
            }
        ', ['id' => $meeting->getId()])->assertSuccessful()->json('data.meetings.data.0.recording');
    }

    /**
     * As a player does: no session, no app or location header, only the address.
     */
    private function play(string $url, array $headers = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->get($url, $headers);
    }

    public function testTheOwnerPlaysTheRecordingFromASignedAddressWithoutASession(): void
    {
        $meeting = $this->recordedMeeting();
        $url = $this->recordingAsSeenBy($this->owner, $meeting)['playback_url'];

        $this->assertIsString($url);
        $this->assertStringContainsString('/meetings/recordings/' . $meeting->recording->getId() . '/playback', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString($meeting->recording->storage_key, $url);

        $whole = $this->play($url);
        $whole->assertOk();
        $whole->assertHeader('Accept-Ranges', 'bytes');
        $whole->assertHeader('Content-Length', (string) strlen(self::AUDIO));
        $whole->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('audio/webm', (string) $whole->headers->get('Content-Type'));
        $this->assertSame(self::AUDIO, $whole->streamedContent());
    }

    public function testARangeIsAnsweredWithThoseBytesOnly(): void
    {
        $url = $this->recordingAsSeenBy($this->owner, $this->recordedMeeting())['playback_url'];
        $size = strlen(self::AUDIO);

        $middle = $this->play($url, ['Range' => 'bytes=10-15']);
        $middle->assertStatus(206);
        $middle->assertHeader('Content-Range', 'bytes 10-15/' . $size);
        $middle->assertHeader('Content-Length', '6');
        $middle->assertHeader('Accept-Ranges', 'bytes');
        $this->assertSame('abcdef', $middle->streamedContent());

        $toTheEnd = $this->play($url, ['Range' => 'bytes=30-']);
        $toTheEnd->assertStatus(206);
        $toTheEnd->assertHeader('Content-Range', 'bytes 30-' . ($size - 1) . '/' . $size);
        $this->assertSame('uvwxyz', $toTheEnd->streamedContent());

        $lastBytes = $this->play($url, ['Range' => 'bytes=-4']);
        $lastBytes->assertStatus(206);
        $this->assertSame('wxyz', $lastBytes->streamedContent());

        $pastTheFile = $this->play($url, ['Range' => 'bytes=20-9999']);
        $pastTheFile->assertStatus(206);
        $pastTheFile->assertHeader('Content-Range', 'bytes 20-' . ($size - 1) . '/' . $size);
        $this->assertSame(substr(self::AUDIO, 20), $pastTheFile->streamedContent());

        $beyond = $this->play($url, ['Range' => 'bytes=' . $size . '-']);
        $beyond->assertStatus(416);
        $beyond->assertHeader('Content-Range', 'bytes */' . $size);
    }

    public function testTheAddressExpiresAndCannotBeChanged(): void
    {
        $meeting = $this->recordedMeeting();
        $other = $this->recordedMeeting();
        Carbon::setTestNow('2026-11-14 10:00:00');
        $url = $this->recordingAsSeenBy($this->owner, $meeting)['playback_url'];

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(
            Carbon::now()->addMinutes(15)->getTimestamp(),
            (int) $query['expires'],
            'Fifteen minutes unless config says otherwise'
        );

        $this->play($url)->assertOk();

        // Another recording under this one's signature, a later expiry, a broken signature, none at all.
        $otherRecording = str_replace(
            '/recordings/' . $meeting->recording->getId() . '/',
            '/recordings/' . $other->recording->getId() . '/',
            $url
        );
        $this->assertNotSame($url, $otherRecording);
        $this->play($otherRecording)->assertStatus(403);
        $this->play(str_replace('expires=' . $query['expires'], 'expires=' . ($query['expires'] + 86400), $url))
            ->assertStatus(403);
        $this->play(substr($url, 0, -4) . 'beef')->assertStatus(403);
        $this->play(strtok($url, '?'))->assertStatus(403);

        Carbon::setTestNow(Carbon::now()->addMinutes(14));
        $this->play($url)->assertOk();

        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $this->play($url)->assertStatus(403);
    }

    public function testTheTimeToLiveComesFromConfig(): void
    {
        config(['meetings.playback.url_ttl_minutes' => 2]);
        Carbon::setTestNow('2026-11-14 10:00:00');
        $url = $this->recordingAsSeenBy($this->owner, $this->recordedMeeting())['playback_url'];

        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        $this->play($url)->assertStatus(403);
    }

    public function testASharedReaderAndACompanyMemberGetAnAddressAndAStrangerDoesNot(): void
    {
        $reader = $this->colleague();
        $stranger = $this->colleague();
        $outsider = $this->createUser();
        $meeting = $this->recordedMeeting();
        $recording = $meeting->recording;
        $service = new RecordingPlaybackService();

        $this->assertNull($this->recordingAsSeenBy($reader, $meeting), 'Not shared yet: the meeting is not listed');
        $this->assertNull($service->urlForUser($recording, $reader));

        $this->shareWith($meeting, ['user_id' => $reader->getId()]);

        $url = $this->recordingAsSeenBy($reader, $meeting)['playback_url'];
        $this->assertIsString($url);
        $this->assertSame(self::AUDIO, $this->play($url)->assertOk()->streamedContent());

        // The stranger is in the same company and was not chosen; the outsider is in another one.
        $this->assertNull($this->recordingAsSeenBy($stranger, $meeting));
        $this->assertNull($service->urlForUser($recording, $stranger));
        $this->assertNull($service->urlForUser($recording, $outsider));
        $this->assertNull($service->urlForUser($recording, null));

        // The field asks for itself: reached through a meeting it was handed, it still says no.
        $this->actingAs($stranger, 'api');
        $this->assertNull(
            new MeetingRecordingQuery()->playbackUrl($recording)
        );

        $meeting->visibility = MeetingVisibilityEnum::COMPANY;
        $meeting->saveOrFail();

        $this->assertIsString($this->recordingAsSeenBy($stranger, $meeting)['playback_url']);
        $this->assertNull($service->urlForUser($recording, $outsider), 'Published to the company, not to the app');
    }

    public function testAPurgedRecordingHasNoAddressAndAnOldOneStopsWorking(): void
    {
        $meeting = $this->recordedMeeting();
        $url = $this->recordingAsSeenBy($this->owner, $meeting)['playback_url'];
        $this->play($url)->assertOk();

        MeetingRecording::query()->whereKey($meeting->recording->getId())->update(['purged_at' => now()]);

        $seen = $this->recordingAsSeenBy($this->owner, $meeting);
        $this->assertNull($seen['playback_url']);
        $this->assertNotNull($seen['purged_at']);
        $this->play($url)->assertStatus(404);
        $this->assertNull(new RecordingPlaybackService()->url($meeting->recording->refresh()));
    }

    public function testAPurgedRecordingIsRefusedForANewTranscript(): void
    {
        $meeting = $this->recordedMeeting();
        MeetingRecording::query()->whereKey($meeting->recording->getId())->update(['purged_at' => '2026-11-14 10:00:00']);

        try {
            new TranscribeMeetingAction($meeting)->execute();
            $this->fail('A purged recording was sent to be transcribed');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('was purged on 2026-11-14', $e->getMessage());
        }

        $this->assertSame(0, $meeting->transcripts()->count(), 'No failed transcript row is left behind');
    }

    public function testAFileMissingFromTheDiskIsNotFound(): void
    {
        $meeting = $this->recordedMeeting();
        $url = $this->recordingAsSeenBy($this->owner, $meeting)['playback_url'];
        Storage::disk('local')->delete($meeting->recording->storage_key);

        $this->play($url)->assertStatus(404);
    }

    public function testAVideoRecordingIsServedAsVideoAndNothingElseIsEverSentBack(): void
    {
        $video = $this->recordedMeeting(mimeType: 'video/webm');
        $response = $this->play($this->recordingAsSeenBy($this->owner, $video)['playback_url']);
        $this->assertStringStartsWith('video/webm', (string) $response->headers->get('Content-Type'));

        $odd = $this->recordedMeeting();
        MeetingRecording::query()->whereKey($odd->recording->getId())->update(['mime_type' => 'text/html']);
        $response = $this->play($this->recordingAsSeenBy($this->owner, $odd)['playback_url']);
        $this->assertStringStartsWith('audio/webm', (string) $response->headers->get('Content-Type'));
    }

    public function testAGuestPlaysTheRecordingOfTheMeetingTheirLinkOpens(): void
    {
        $meeting = $this->recordedMeeting();
        $token = $this->shareWith($meeting, ['email' => 'guest@example.com']);
        $this->assertIsString($token);

        Auth::forgetGuards();
        $recording = $this->graphQL('
            query($token: String!) { sharedMeeting(token: $token) { recording { mime_type playback_url } } }
        ', ['token' => $token])->assertSuccessful()->json('data.sharedMeeting.recording');

        $this->assertIsString($recording['playback_url']);
        $this->assertSame(
            'klmn',
            $this->play($recording['playback_url'], ['Range' => 'bytes=20-23'])->assertStatus(206)->streamedContent()
        );

        Auth::forgetGuards();
        $this->graphQL('
            query { sharedMeeting(token: "not-a-token") { recording { playback_url } } }
        ')->assertGraphQLErrorMessage('No shared meeting found');
    }

    public function testADiskThatSignsItsOwnAddressesServesTheFileItself(): void
    {
        // Not Laravel's local adapter, and able to sign: what an S3 disk looks like to the service.
        $root = storage_path('framework/testing/disks/meeting-playback-signing');
        $signing = new FilesystemAdapter(
            new Filesystem($adapter = new LocalFilesystemAdapter($root)),
            $adapter,
            ['root' => $root]
        );
        $asked = [];
        $signing->buildTemporaryUrlsUsing(
            function (string $path, DateTimeInterface $expiresAt, array $options) use (&$asked): string {
                $asked = ['path' => $path, 'expires' => $expiresAt->getTimestamp(), 'options' => $options];

                return 'https://bucket.example.test/' . $path . '?X-Amz-Signature=abc';
            }
        );
        Storage::set('s3', $signing);
        Carbon::setTestNow('2026-11-14 10:00:00');

        try {
            $meeting = $this->recordedMeeting(disk: 's3');
            $url = $this->recordingAsSeenBy($this->owner, $meeting)['playback_url'];

            $this->assertSame(
                'https://bucket.example.test/' . $meeting->recording->storage_key . '?X-Amz-Signature=abc',
                $url
            );
            $this->assertSame($meeting->recording->storage_key, $asked['path']);
            $this->assertSame(Carbon::now()->addMinutes(15)->getTimestamp(), $asked['expires']);
            $this->assertSame('audio/webm', $asked['options']['ResponseContentType']);
        } finally {
            $signing->deleteDirectory('meetings');
        }
    }
}
