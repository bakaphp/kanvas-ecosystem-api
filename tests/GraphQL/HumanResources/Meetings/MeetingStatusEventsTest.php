<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use App\GraphQL\Ecosystem\Queries\Config\ConfigManagement;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Enums\MeetingStatusEnum;
use Kanvas\HumanResources\Meetings\Events\Enums\MeetingWebhookDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Events\Jobs\SendMeetingCompletedWebhookJob;
use Kanvas\HumanResources\Meetings\Events\MeetingStatusEvent;
use Kanvas\HumanResources\Meetings\Events\Models\MeetingWebhookDelivery;
use Kanvas\HumanResources\Meetings\Events\Support\MeetingBroadcastChannel;
use Kanvas\HumanResources\Meetings\Events\Support\MeetingWebhookSignature;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\GenerateMeetingNotesAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\UpdateMeetingTranscriptStatusAction;
use Kanvas\HumanResources\Meetings\Transcripts\Enums\MeetingTranscriptStatusEnum;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\GraphQL\HumanResources\Meetings\Concerns\MakesNotedMeetings;
use Tests\TestCase;

class MeetingStatusEventsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesNotedMeetings;

    protected $connectionsToTransact = [null, 'hr'];

    private const string HOOK = 'https://93.184.216.34/hooks/meetings';
    private const string SECRET = 'whsec-quillbrook-0123456789';

    /**
     * @return list<array<string, mixed>>
     */
    private function broadcastsOf(Meeting $meeting): array
    {
        return Event::dispatched(
            MeetingStatusEvent::class,
            static fn (MeetingStatusEvent $event): bool => $event->payload['id'] === $meeting->getId()
        )->map(static fn (array $call): array => $call[0]->broadcastWith())->values()->all();
    }

    /**
     * A company with the webhook on. Its settings live in Redis, which nothing rolls back: the
     * caller forgets them in `finally`.
     */
    private function companyWithWebhook(string $url = self::HOOK): Companies
    {
        $company = $this->freshCompany();
        $company->set(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value, $url);
        $company->setEncrypted(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value, self::SECRET);

        return $company;
    }

    private function forgetWebhook(Companies $company): void
    {
        $company->del(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value);
        $company->del(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value);
    }

    /**
     * The delivery of a meeting whose notes were just written, with its job held back for the test to run.
     */
    private function queuedDelivery(Companies $company): MeetingWebhookDelivery
    {
        Bus::fake([SendMeetingCompletedWebhookJob::class]);
        $meeting = $this->recordedMeeting($company);

        new GenerateMeetingNotesAction($this->completedTranscript($meeting), $this->notesAgent())->execute();

        return MeetingWebhookDelivery::query()->where('meetings_id', $meeting->getId())->firstOrFail();
    }

    public function testEveryStatusChangeAndTheNotesAreBroadcastWithoutWhatWasSaid(): void
    {
        Event::fake([MeetingStatusEvent::class]);
        $meeting = $this->newMeeting();

        $this->attachRecording($meeting);
        $failed = $this->pendingTranscript($meeting);
        new UpdateMeetingTranscriptStatusAction($failed, MeetingTranscriptStatusEnum::FAILED, 'no_speech')->execute();
        $transcript = $this->completedTranscript($meeting);
        new GenerateMeetingNotesAction($transcript, $this->notesAgent())->execute();

        $broadcasts = $this->broadcastsOf($meeting);

        $this->assertSame(
            [
                ['uploaded', 'status'],
                ['transcribing', 'status'],
                ['failed', 'status'],
                ['transcribing', 'status'],
                ['completed', 'status'],
                ['completed', 'notes_ready'],
            ],
            array_map(static fn (array $sent): array => [$sent['status'], $sent['change']], $broadcasts)
        );
        $this->assertNull($broadcasts[0]['transcript']);
        $this->assertSame(
            ['id' => $failed->getId(), 'version' => 1, 'status' => 'failed', 'error_code' => 'no_speech'],
            $broadcasts[2]['transcript']
        );
        $this->assertSame(
            ['id' => $transcript->getId(), 'version' => 2, 'status' => 'completed', 'error_code' => null],
            $broadcasts[5]['transcript']
        );

        foreach ($broadcasts as $sent) {
            $this->assertSame(['id', 'uuid', 'status', 'change', 'transcript', 'at'], array_keys($sent));
            $this->assertSame([$meeting->getId(), $meeting->uuid], [$sent['id'], $sent['uuid']]);
        }

        $everything = (string) json_encode($broadcasts, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::SPOKEN, $everything);
        $this->assertStringNotContainsString('Subida por partes lista', $everything);
        $this->assertStringNotContainsString($meeting->title, $everything);

        $event = Event::dispatched(MeetingStatusEvent::class)->last()[0];
        $this->assertSame('meeting.status', $event->broadcastAs());
        $this->assertSame(
            [
                'meeting-' . $meeting->uuid,
                'meetings-app-' . $meeting->apps_id . '-company-' . $meeting->companies_id . '-user-' . $this->owner()->uuid,
            ],
            array_map(static fn ($channel): string => $channel->name, $event->broadcastOn())
        );
    }

    public function testASaveThatLeavesTheStatusAloneBroadcastsNothing(): void
    {
        Event::fake([MeetingStatusEvent::class]);
        $meeting = $this->recordedMeeting();
        $transcript = $this->pendingTranscript($meeting);
        $before = count($this->broadcastsOf($meeting));

        new UpdateMeetingTranscriptStatusAction($transcript, MeetingTranscriptStatusEnum::PROCESSING)->execute();
        $meeting->refresh()->update(['title' => 'Renamed']);

        $this->assertCount($before, $this->broadcastsOf($meeting));
    }

    public function testABroadcasterThatIsDownFailsNeitherTheUploadNorTheNotes(): void
    {
        Exceptions::fake();
        $this->mock(BroadcastFactory::class)
            ->shouldReceive('queue')
            ->andThrow(new RuntimeException('The broadcaster is down'));

        $meeting = $this->recordedMeeting();
        $note = new GenerateMeetingNotesAction($this->completedTranscript($meeting), $this->notesAgent())->execute();

        $this->assertSame(MeetingStatusEnum::COMPLETED, $meeting->refresh()->status);
        $this->assertNotNull($note);
        Exceptions::assertReported(
            static fn (RuntimeException $e): bool => $e->getMessage() === 'The broadcaster is down'
        );
    }

    public function testAClientIsToldWhichChannelToListenOn(): void
    {
        $meeting = $this->newMeeting();

        $this->graphQL('query($id: Mixed!) {
            meetings(where: {column: ID, operator: EQ, value: $id}) { data { broadcast_channel } }
        }', ['id' => $meeting->getId()])
            ->assertJsonPath('data.meetings.data.0.broadcast_channel', MeetingBroadcastChannel::forMeeting($meeting));
    }

    /**
     * Serial, like the webhook tests below: a company setting is written to Redis, which every test
     * process shares.
     */
    #[Group('serial')]
    public function testTheCompanyWebhookIsSignedAndSentOncePerTranscriptVersion(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $company = $this->companyWithWebhook();

        try {
            $meeting = $this->recordedMeeting($company);
            $transcript = $this->completedTranscript($meeting);

            new GenerateMeetingNotesAction($transcript, $this->notesAgent())->execute();
            // The same version written again: a retried job, a rewrite with another template.
            new GenerateMeetingNotesAction($transcript, $this->notesAgent())->execute();

            Http::assertSentCount(1);
            $request = Http::recorded()[0][0];
            $body = $request->body();
            $timestamp = $request->header(MeetingWebhookSignature::TIMESTAMP_HEADER)[0];
            $delivery = MeetingWebhookDelivery::query()->where('meetings_id', $meeting->getId())->sole();

            $this->assertSame(self::HOOK, $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame(
                'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET),
                $request->header(MeetingWebhookSignature::SIGNATURE_HEADER)[0]
            );
            $this->assertEqualsWithDelta(time(), (int) $timestamp, 60);
            $this->assertSame('meeting.completed', $request->header(MeetingWebhookSignature::EVENT_HEADER)[0]);
            $this->assertSame($delivery->uuid, $request->header(MeetingWebhookSignature::DELIVERY_HEADER)[0]);

            $sent = json_decode($body, true);
            $this->assertSame('meeting.completed', $sent['event']);
            $this->assertSame($delivery->uuid, $sent['delivery_id']);
            $this->assertSame(1, $sent['transcript_version']);
            $this->assertSame($meeting->uuid, $sent['meeting']['uuid']);
            $this->assertSame('Subida por partes lista', $sent['insights']['headline']);
            $this->assertStringContainsString('Se despliega el viernes', $sent['report']);
            $this->assertNull($sent['transcript']);
            $this->assertStringNotContainsString(self::SPOKEN, $body);
            $this->assertStringNotContainsString(self::SECRET, $body);
            $this->assertSame(MeetingWebhookDeliveryStatusEnum::DELIVERED, $delivery->status);
            $this->assertSame([1, 200], [$delivery->attempts, $delivery->response_status]);

            new GenerateMeetingNotesAction($this->completedTranscript($meeting), $this->notesAgent())->execute();

            Http::assertSentCount(2);
            $again = json_decode(Http::recorded()[1][0]->body(), true);
            $this->assertSame(2, $again['transcript_version']);
            $this->assertNotSame($sent['delivery_id'], $again['delivery_id']);
        } finally {
            $this->forgetWebhook($company);
        }
    }

    public function testACompanyWithoutTheSettingIsSentNothing(): void
    {
        Http::fake();
        $meeting = $this->recordedMeeting($this->freshCompany());

        new GenerateMeetingNotesAction($this->completedTranscript($meeting), $this->notesAgent())->execute();

        Http::assertNothingSent();
        $this->assertSame(0, MeetingWebhookDelivery::query()->where('meetings_id', $meeting->getId())->count());
    }

    #[Group('serial')]
    public function testARefusalIsNotRetriedAndAnOutageIs(): void
    {
        $company = $this->companyWithWebhook();

        try {
            // One stub for the whole test: a second `Http::fake()` would queue behind the first.
            $answer = 422;
            Http::fake(function () use (&$answer) {
                return Http::response(['status' => $answer], $answer);
            });
            $refused = $this->queuedDelivery($company);
            $job = new SendMeetingCompletedWebhookJob($refused)->withFakeQueueInteractions();
            $job->handle();

            $job->assertNotReleased();
            $this->assertSame(MeetingWebhookDeliveryStatusEnum::FAILED, $refused->refresh()->status);
            $this->assertSame(422, $refused->response_status);

            // Run again by mistake: a delivery that ended is not sent a second time.
            new SendMeetingCompletedWebhookJob($refused)->withFakeQueueInteractions()->handle();
            Http::assertSentCount(1);

            $answer = 503;
            $down = $this->queuedDelivery($company);
            $job = new SendMeetingCompletedWebhookJob($down)->withFakeQueueInteractions();
            $job->handle();

            $job->assertReleased(SendMeetingCompletedWebhookJob::BACKOFF[0]);
            $this->assertSame(MeetingWebhookDeliveryStatusEnum::PENDING, $down->refresh()->status);
            $this->assertSame([1, 503], [$down->attempts, $down->response_status]);

            $answer = 200;
            $retry = new SendMeetingCompletedWebhookJob($down)->withFakeQueueInteractions();
            $retry->handle();

            $retry->assertNotReleased();
            $this->assertSame(MeetingWebhookDeliveryStatusEnum::DELIVERED, $down->refresh()->status);
            $this->assertSame(2, $down->attempts);
        } finally {
            $this->forgetWebhook($company);
        }
    }

    #[Group('serial')]
    public function testAPrivateAddressOrASecretKeptInTheClearSendsNothing(): void
    {
        Http::fake();
        $company = $this->companyWithWebhook('http://169.254.169.254/latest/meta-data');

        try {
            $internal = $this->queuedDelivery($company);
            $job = new SendMeetingCompletedWebhookJob($internal)->withFakeQueueInteractions();
            $job->handle();

            $job->assertNotReleased();
            $this->assertSame(MeetingWebhookDeliveryStatusEnum::FAILED, $internal->refresh()->status);
            $this->assertStringContainsString('not a public', (string) $internal->reason);

            $company->set(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value, self::HOOK);
            $company->set(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value, self::SECRET);
            $unsigned = $this->queuedDelivery($company);
            new SendMeetingCompletedWebhookJob($unsigned)->withFakeQueueInteractions()->handle();

            $this->assertSame(MeetingWebhookDeliveryStatusEnum::FAILED, $unsigned->refresh()->status);
            $this->assertStringContainsString('signing secret', (string) $unsigned->reason);
            Http::assertNothingSent();
        } finally {
            $this->forgetWebhook($company);
        }
    }

    #[Group('serial')]
    public function testTheSecretIsStoredEncryptedAndNoQueryTellsIt(): void
    {
        $company = $this->owner()->getCurrentCompany();
        $set = 'mutation($url: String, $secret: String) {
            setMeetingCompletedWebhook(url: $url, secret: $secret) { url has_secret }
        }';

        try {
            $this->graphQL($set, ['url' => 'http://10.0.0.8/hook', 'secret' => self::SECRET])
                ->assertGraphQLErrorMessage('The webhook address must be a public https or http address');
            $this->graphQL($set, ['url' => self::HOOK])
                ->assertGraphQLErrorMessage('The webhook needs a secret to sign its calls with');

            $stored = $this->graphQL($set, ['url' => self::HOOK, 'secret' => self::SECRET]);
            $stored->assertJsonPath('data.setMeetingCompletedWebhook', ['url' => self::HOOK, 'has_secret' => true]);
            $this->assertStringNotContainsString(self::SECRET, $stored->getContent());
            $this->assertTrue($company->isSecret(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value));
            $this->assertSame(self::SECRET, $company->get(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value));

            $this->graphQL('{ meetingCompletedWebhook { url has_secret } }')
                ->assertJsonPath('data.meetingCompletedWebhook', ['url' => self::HOOK, 'has_secret' => true]);

            // The generic settings queries (app key only) are the other way a setting is read.
            $settings = new ConfigManagement();
            $lookup = ['entity_uuid' => $company->uuid, 'key' => MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value];
            $this->assertNull($settings->getCompanySettingByKey(null, $lookup));
            $this->assertStringNotContainsString(
                self::SECRET,
                (string) json_encode($settings->getCompanySetting(null, $lookup))
            );

            $this->graphQL($set, ['url' => null])
                ->assertJsonPath('data.setMeetingCompletedWebhook', ['url' => null, 'has_secret' => false]);
        } finally {
            $this->forgetWebhook($company);
        }
    }
}
