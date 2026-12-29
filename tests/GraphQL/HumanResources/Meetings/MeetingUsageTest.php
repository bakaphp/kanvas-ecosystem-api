<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\GenerateMeetingNotesAction;
use Kanvas\HumanResources\Meetings\Notes\Jobs\GenerateMeetingNotesJob;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\TranscribeMeetingAction;
use Kanvas\HumanResources\Meetings\Transcripts\Agents\TranscriptAgent;
use Kanvas\HumanResources\Meetings\Usage\Enums\MeetingUsageKindEnum;
use Kanvas\HumanResources\Meetings\Usage\Models\MeetingUsage;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Providers\ProviderResponse;
use RuntimeException;
use Tests\GraphQL\HumanResources\Meetings\Concerns\MakesNotedMeetings;
use Tests\GraphQL\HumanResources\Meetings\Concerns\MakesRecordingFiles;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;

class MeetingUsageTest extends TestCase
{
    use DatabaseTransactions;
    use MakesNotedMeetings;
    use MakesRecordingFiles;

    protected $connectionsToTransact = [null, 'hr', 'intelligence'];

    private const string PRICED_MODEL = 'meeting-usage-priced-model';
    private const string SEGMENTS = '{"segments": [{"speaker": "spk:0", "text": "Buenos días a todos.", "start_ms": 0, "end_ms": 900}]}';

    /**
     * A provider that answers `$reply` on `$model` and reports `$usage`, or none.
     */
    private function meteredProvider(string $reply, string $model, ?Usage $usage): FakeNeuronProvider
    {
        return new class ($reply, $model, $usage) extends FakeNeuronProvider {
            public function __construct(
                string $response,
                private readonly string $model,
                private readonly ?Usage $usage,
            ) {
                parent::__construct($response);
            }

            public function getModel(): string
            {
                return $this->model;
            }

            public function chat(Message ...$messages): ProviderResponse
            {
                $message = new AssistantMessage($this->response);

                return $this->respond($this->usage !== null ? $message->setUsage($this->usage) : $message);
            }
        };
    }

    /**
     * 2 USD a million in, 10 out, 0.5 for the part of the prompt read from the cache.
     */
    private function priceTheModel(): void
    {
        DB::connection('intelligence')->table('model_pricing')->insert([
            'provider' => 'meeting-usage-test',
            'model' => self::PRICED_MODEL,
            'input_per_million' => 2.0,
            'output_per_million' => 10.0,
            'cache_read_per_million' => 0.5,
            'cache_write_per_million' => null,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'source' => 'manual',
            'is_deleted' => 0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * A meeting whose recording is a real second of audio, for a run that cuts it with ffmpeg.
     */
    private function meetingWithAudio(): Meeting
    {
        $bytes = $this->recordingBytes();
        $disk = (string) config('filesystems.default');
        Storage::fake($disk);

        $meeting = $this->newMeeting();
        $key = 'meetings/' . $meeting->uuid . '/audio.webm';
        Storage::disk($disk)->put($key, $bytes);

        new AttachMeetingRecordingAction(
            MeetingRecordingData::from($meeting, [
                'storage_key' => $key,
                'mime_type' => 'audio/webm',
                'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ]),
        )->execute();

        return $meeting;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function usageRow(Meeting $meeting, MeetingUsageKindEnum $kind, array $attributes = []): MeetingUsage
    {
        return MeetingUsage::query()->create([
            'apps_id' => $meeting->apps_id,
            'companies_id' => $meeting->companies_id,
            'meetings_id' => $meeting->getId(),
            'agent_kind' => $kind->value,
            'provider' => 'gemini',
            'model' => 'gemini-test',
            ...$attributes,
        ]);
    }

    /**
     * @return array<string, array<string, mixed>> keyed by agent kind
     */
    private function totals(array $variables = []): array
    {
        return collect($this->graphQL('query($from: DateTime, $to: DateTime) {
            meetingUsage(from: $from, to: $to) {
                agent_kind runs input_tokens output_tokens audio_minutes cost_usd unpriced_runs
            }
        }', $variables)->json('data.meetingUsage'))->keyBy('agent_kind')->all();
    }

    public function testANotesRunIsRecordedWithItsTokensAndPricedWhenTheModelIsKnown(): void
    {
        $this->priceTheModel();
        $meeting = $this->recordedMeeting();
        $transcript = $this->completedTranscript($meeting);
        $priced = $this->meteredProvider($this->report(), self::PRICED_MODEL, new Usage(1_000_000, 200_000, 400_000));

        new GenerateMeetingNotesAction($transcript, $this->notesAgent($priced))->execute();

        $row = MeetingUsage::query()->where('meetings_id', $meeting->getId())->sole();
        $this->assertSame(MeetingUsageKindEnum::NOTES, $row->agent_kind);
        $this->assertSame(['fake', self::PRICED_MODEL], [$row->provider, $row->model]);
        $this->assertSame([$meeting->apps_id, $meeting->companies_id], [$row->apps_id, $row->companies_id]);
        $this->assertSame($transcript->getId(), $row->meeting_transcripts_id);
        $this->assertSame([1_000_000, 200_000], [$row->input_tokens, $row->output_tokens]);
        $this->assertNull($row->audio_seconds);
        // 600k fresh input at 2, 400k cached at 0.5, 200k out at 10.
        $this->assertEqualsWithDelta(1.2 + 0.2 + 2.0, $row->cost_usd, 0.000001);

        // A model with no price on record is never written as free.
        $unknown = $this->meteredProvider($this->report(), 'meeting-usage-unknown-model', new Usage(500, 100));
        new GenerateMeetingNotesAction($transcript, $this->notesAgent($unknown))->execute();

        $unpriced = MeetingUsage::query()->where('meetings_id', $meeting->getId())->orderByDesc('id')->firstOrFail();
        $this->assertSame([500, 100], [$unpriced->input_tokens, $unpriced->output_tokens]);
        $this->assertNull($unpriced->cost_usd);
    }

    public function testATranscriptRunIsRecordedWithTheAudioItSentEvenWithoutReportedTokens(): void
    {
        Bus::fake([GenerateMeetingNotesJob::class]);
        $this->priceTheModel();
        $meeting = $this->meetingWithAudio();
        $metered = new TranscriptAgent()->runWith(
            $this->meteredProvider(self::SEGMENTS, self::PRICED_MODEL, new Usage(30_000, 1_000)),
            'fake'
        );

        $transcript = new TranscribeMeetingAction($meeting, $metered)->execute();

        $this->assertSame('completed', $transcript->status->value);
        $row = MeetingUsage::query()->where('meetings_id', $meeting->getId())->sole();
        $this->assertSame(MeetingUsageKindEnum::TRANSCRIPT, $row->agent_kind);
        $this->assertSame($transcript->getId(), $row->meeting_transcripts_id);
        $this->assertSame([30_000, 1_000], [$row->input_tokens, $row->output_tokens]);
        $this->assertEqualsWithDelta(1.0, $row->audio_seconds, 0.2);
        $this->assertEqualsWithDelta(0.06 + 0.01, $row->cost_usd, 0.000001);

        // A provider that reports nothing, answering something the run cannot use: the call was
        // still made, so the audio it was sent is still on record.
        $silent = new TranscriptAgent()->runWith($this->meteredProvider('I could not hear that.', self::PRICED_MODEL, null), 'fake');
        $broken = new TranscribeMeetingAction($meeting, $silent)->execute();

        $this->assertSame('failed', $broken->status->value);
        $unmetered = MeetingUsage::query()->where('meeting_transcripts_id', $broken->getId())->sole();
        $this->assertNull($unmetered->input_tokens);
        $this->assertNull($unmetered->output_tokens);
        $this->assertNull($unmetered->cost_usd);
        $this->assertEqualsWithDelta(1.0, $unmetered->audio_seconds, 0.2);
    }

    public function testUsageThatCannotBeRecordedFailsNeitherTheNoteNorTheReply(): void
    {
        Exceptions::fake();
        $meeting = $this->recordedMeeting();
        MeetingUsage::creating(static fn () => throw new RuntimeException('The usage table is gone'));

        try {
            $note = new GenerateMeetingNotesAction(
                $this->completedTranscript($meeting),
                $this->notesAgent($this->meteredProvider($this->report(), self::PRICED_MODEL, new Usage(10, 5)))
            )->execute();
        } finally {
            MeetingUsage::flushEventListeners();
        }

        $this->assertNotNull($note);
        $this->assertStringContainsString('Subida por partes lista', $note->body);
        $this->assertSame(0, MeetingUsage::query()->where('meetings_id', $meeting->getId())->count());
        Exceptions::assertReported(
            static fn (RuntimeException $e): bool => $e->getMessage() === 'The usage table is gone'
        );
    }

    public function testTotalsAreOfTheRequestsCompanyAndNoOther(): void
    {
        $mine = $this->recordedMeeting($this->owner()->getCurrentCompany());
        $theirs = $this->recordedMeeting($this->freshCompany());
        $before = $this->totals();

        $this->usageRow($mine, MeetingUsageKindEnum::TRANSCRIPT, [
            'input_tokens' => 1000, 'output_tokens' => 200, 'audio_seconds' => 900, 'cost_usd' => 0.25,
        ]);
        $this->usageRow($mine, MeetingUsageKindEnum::TRANSCRIPT, ['audio_seconds' => 330]);
        $this->usageRow($mine, MeetingUsageKindEnum::NOTES, [
            'input_tokens' => 5000, 'output_tokens' => 700, 'cost_usd' => 0.031,
        ]);
        $this->usageRow($theirs, MeetingUsageKindEnum::TRANSCRIPT, [
            'input_tokens' => 99_000, 'output_tokens' => 9_000, 'audio_seconds' => 6000, 'cost_usd' => 40,
        ]);
        $this->usageRow($theirs, MeetingUsageKindEnum::NOTES, ['input_tokens' => 77_000, 'cost_usd' => 30]);

        $after = $this->totals();
        $grew = static fn (string $kind, string $field): float => round(
            (float) $after[$kind][$field] - (float) $before[$kind][$field],
            6
        );

        $this->assertSame(['TRANSCRIPT', 'NOTES'], array_keys($after));
        $this->assertSame(
            [2.0, 1000.0, 200.0, 20.5, 0.25, 1.0],
            array_map(
                static fn (string $field): float => $grew('TRANSCRIPT', $field),
                ['runs', 'input_tokens', 'output_tokens', 'audio_minutes', 'cost_usd', 'unpriced_runs']
            )
        );
        $this->assertSame(
            [1.0, 5000.0, 700.0, 0.0, 0.031, 0.0],
            array_map(
                static fn (string $field): float => $grew('NOTES', $field),
                ['runs', 'input_tokens', 'output_tokens', 'audio_minutes', 'cost_usd', 'unpriced_runs']
            )
        );

        // A window that ends before today holds none of it.
        $past = $this->totals(['from' => '2020-01-01 00:00:00', 'to' => '2020-12-31 23:59:59']);
        $this->assertSame([0, 0], [$past['TRANSCRIPT']['runs'], $past['NOTES']['runs']]);
        $this->assertSame(
            $after['NOTES']['runs'],
            $this->totals(['from' => now()->subYears(30)->toDateTimeString()])['NOTES']['runs']
        );
    }

    public function testOnlyAnAdminReadsTheCompanyTotalsAndOnlyTheOwnerAMeetingsUsage(): void
    {
        $meeting = $this->recordedMeeting(attributes: ['visibility' => MeetingVisibilityEnum::COMPANY->value]);
        $this->usageRow($meeting, MeetingUsageKindEnum::NOTES, ['input_tokens' => 10, 'output_tokens' => 5]);
        $usage = 'query($id: Mixed!) {
            meetings(scope: ALL, where: {column: ID, operator: EQ, value: $id}) {
                data { is_owner usage { agent_kind input_tokens output_tokens cost_usd audio_seconds model } }
            }
        }';

        $this->graphQL($usage, ['id' => $meeting->getId()])->assertJsonPath('data.meetings.data.0', [
            'is_owner' => true,
            'usage' => [[
                'agent_kind' => 'NOTES',
                'input_tokens' => 10,
                'output_tokens' => 5,
                'cost_usd' => null,
                'audio_seconds' => null,
                'model' => 'gemini-test',
            ]],
        ]);

        $owner = $this->owner();
        $company = $owner->getCurrentCompany();
        $colleague = $this->createUser();
        $company->associateUser($colleague, 1, $company->branch);
        $company->associateUserApp($colleague, app(Apps::class), 1);

        try {
            $this->actingAs($colleague, 'api');
            $headers = [AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $company->branch->uuid];

            $this->graphQL($usage, ['id' => $meeting->getId()], [], $headers)
                ->assertJsonPath('data.meetings.data.0', ['is_owner' => false, 'usage' => []]);

            $this->actingAs(Users::factory()->create(), 'api');
            $this->graphQL('{ meetingUsage { runs } }')->assertGraphQLErrorMessage(
                'You are not authorized to perform this action please contact your administrator'
            );
        } finally {
            $this->actingAs($owner, 'api');
        }
    }
}
