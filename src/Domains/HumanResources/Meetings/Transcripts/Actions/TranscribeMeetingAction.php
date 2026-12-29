<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Transcripts\Actions;

use Baka\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Jobs\GenerateMeetingNotesJob;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Transcripts\Agents\TranscriptAgent;
use Kanvas\HumanResources\Meetings\Transcripts\DataTransferObject\MeetingTranscript as MeetingTranscriptData;
use Kanvas\HumanResources\Meetings\Transcripts\Enums\MeetingTranscriptStatusEnum;
use Kanvas\HumanResources\Meetings\Transcripts\Exceptions\TranscriptProviderException;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Transcripts\Services\RecordingAudioService;
use Kanvas\HumanResources\Meetings\Transcripts\Services\SpeakerHintService;
use Kanvas\HumanResources\Meetings\Transcripts\Services\TranscriptAgentService;
use Kanvas\HumanResources\Meetings\Usage\Actions\RecordMeetingUsageAction;
use Kanvas\HumanResources\Meetings\Usage\Enums\MeetingUsageKindEnum;
use NeuronAI\Chat\Messages\Message;
use Throwable;

class TranscribeMeetingAction
{
    public const string OWNER_FALLBACK_NAME = 'Meeting owner';
    public const string ERROR_NO_SPEECH = 'no_speech';
    public const string ERROR_FAILED = 'transcription_failed';
    public const string ERROR_INTERRUPTED = 'transcription_interrupted';

    /**
     * The length of the chunk being transcribed, for the usage row its reply writes.
     */
    private ?float $audioSecondsSent = null;

    /**
     * @param TranscriptAgent|null $handler a ready agent, so a test runs without a live provider
     */
    public function __construct(
        protected readonly Meeting $meeting,
        protected readonly ?TranscriptAgent $handler = null,
    ) {
    }

    /**
     * Writes a new transcript version for the meeting's recording. Every outcome is a transcript row:
     * a run that cannot start or breaks is stored as failed with its error code, so the meeting never
     * stays in `transcribing` and the client has something to show. A completed one queues the notes.
     */
    public function execute(): MeetingTranscript
    {
        $recording = $this->meeting->recording()->first();

        if ($recording === null) {
            throw new ValidationException('Meeting ' . $this->meeting->getId() . ' has no recording to transcribe');
        }

        // Said before a transcript row is made: there is no audio left to fail on, and the meeting
        // keeps the transcript it has.
        if ($recording->purged_at !== null) {
            throw new ValidationException(
                'The recording of meeting ' . $this->meeting->getId() . ' was purged on '
                . $recording->purged_at->toDateString() . ' and cannot be transcribed again'
            );
        }

        try {
            $handler = $this->handler ?? new TranscriptAgentService()->handlerFor($this->meeting);
        } catch (TranscriptProviderException $e) {
            report($e);

            return $this->fail($this->createTranscript($e->provider, $e->model), $e->errorCode);
        }

        $transcript = $this->createTranscript($handler->providerName(), $handler->resolvedModelName());
        $handler->onReply(fn (?Message $reply) => new RecordMeetingUsageAction(
            meeting: $this->meeting,
            kind: MeetingUsageKindEnum::TRANSCRIPT,
            provider: $handler->providerName(),
            model: $handler->resolvedModelName(),
            reply: $reply,
            transcript: $transcript,
            audioSeconds: $this->audioSecondsSent,
        )->execute());

        try {
            new UpdateMeetingTranscriptStatusAction($transcript, MeetingTranscriptStatusEnum::PROCESSING)->execute();
            $segments = $this->segments($recording, $handler, $transcript);

            if ($segments === []) {
                return $this->fail($transcript, self::ERROR_NO_SPEECH);
            }

            $transcript = new StoreMeetingTranscriptSegmentsAction($transcript, $segments)->execute();
        } catch (Throwable $e) {
            report($e);

            return $this->fail($transcript, self::ERROR_FAILED);
        }

        // Outside the try: a note that cannot be written must not turn a good transcript into a failed one.
        GenerateMeetingNotesJob::dispatch($transcript);

        return $transcript;
    }

    /**
     * Speaker labels are only consistent inside one request, so each chunk (and each channel of it) is
     * its own `source_key`: "spk:0" of the second quarter hour is not assumed to be "spk:0" of the
     * first. The client's speaker hints are what joins them into one person across the meeting.
     *
     * @return list<array{text: string, speaker_label: ?string, source_key: string, start_ms: ?int, end_ms: ?int, channel: ?int, display_name?: string}>
     */
    protected function segments(MeetingRecording $recording, TranscriptAgent $handler, MeetingTranscript $transcript): array
    {
        $workDir = storage_path('app/meeting-transcripts/' . Str::uuid());

        try {
            $audio = new RecordingAudioService();
            $segments = $this->heard($audio->chunks($recording, $workDir), $handler, $transcript);

            // Channels are put back in order by their times. A model that gave none (timestamps off)
            // would leave one side's whole talk before the other's, so the recording is read as one mix.
            if ($this->isPerChannelWithoutTimes($segments)) {
                $mix = $audio->chunks($recording, $workDir . '/mix', perChannel: false);
                $segments = $this->heard($mix, $handler, $transcript, 'mix-');
            }

            return $this->named($this->inSpokenOrder($segments), $recording);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * @param list<array{path: string, offset_ms: int, part: int, channel: ?int}> $chunks
     */
    private function heard(
        array $chunks,
        TranscriptAgent $handler,
        MeetingTranscript $transcript,
        string $threadPrefix = ''
    ): array {
        $segments = [];
        $audio = new RecordingAudioService();

        foreach ($chunks as $index => $chunk) {
            // A length only the usage row needs: a probe that hangs must not cost the transcript.
            $this->audioSecondsSent = rescue(fn () => $audio->seconds($chunk['path']));
            $heard = $handler->transcribe(
                $chunk['path'],
                RecordingAudioService::CHUNK_MIME_TYPE,
                'meeting-transcript-' . $transcript->getId() . '-' . $threadPrefix . $index,
            );

            // A turn the model gave no time for was said after the one before it.
            $heardAt = $chunk['offset_ms'];

            foreach ($heard as $segment) {
                $heardAt = $segment['start_ms'] !== null ? $segment['start_ms'] + $chunk['offset_ms'] : $heardAt;
                $segments[] = [
                    ...$segment,
                    'source_key' => self::sourceKey($chunk, count($chunks)),
                    'channel' => $chunk['channel'],
                    'start_ms' => $segment['start_ms'] !== null ? $segment['start_ms'] + $chunk['offset_ms'] : null,
                    'end_ms' => $segment['end_ms'] !== null ? $segment['end_ms'] + $chunk['offset_ms'] : null,
                    'heard_at' => $heardAt,
                ];
            }
        }

        return $segments;
    }

    private function isPerChannelWithoutTimes(array $segments): bool
    {
        $timed = [];
        $channels = [];

        foreach ($segments as $segment) {
            if (is_int($segment['channel'])) {
                $channels[$segment['channel']] = true;
                // Per chunk and channel (the source key): timed in the first quarter hour says nothing of the next.
                $timed[$segment['source_key']] = ($timed[$segment['source_key']] ?? false) || $segment['start_ms'] !== null;
            }
        }

        // One untimed turn keeps its place after the turn before it; a channel with no time at all has none.
        return count($channels) > 1 && in_array(false, $timed, true);
    }

    protected function createTranscript(string $provider, string $model): MeetingTranscript
    {
        return new CreateMeetingTranscriptAction(
            new MeetingTranscriptData($this->meeting, mb_substr($provider, 0, 64), mb_substr($model, 0, 128)),
        )->execute();
    }

    protected function fail(MeetingTranscript $transcript, string $errorCode): MeetingTranscript
    {
        return new UpdateMeetingTranscriptStatusAction(
            $transcript,
            MeetingTranscriptStatusEnum::FAILED,
            $errorCode,
        )->execute();
    }

    private static function sourceKey(array $chunk, int $chunks): string
    {
        return $chunks === 1
            ? 'full'
            : 'part-' . ($chunk['part'] + 1) . ($chunk['channel'] !== null ? '-ch' . $chunk['channel'] : '');
    }

    /**
     * Channels are transcribed one after the other; the transcript reads as the conversation went.
     */
    private function inSpokenOrder(array $segments): array
    {
        $order = array_keys($segments);
        usort(
            $order,
            static fn (int $a, int $b): int => [$segments[$a]['heard_at'], $a] <=> [$segments[$b]['heard_at'], $b]
        );

        return array_map(static fn (int $index): array => Arr::except($segments[$index], 'heard_at'), $order);
    }

    private function named(array $segments, MeetingRecording $recording): array
    {
        $ownerChannels = array_keys(array_filter(
            $recording->channel_map ?? [],
            static fn (mixed $source): bool => is_string($source) && in_array(strtolower($source), ['microphone', 'mic'], true),
        ));
        $owner = $this->meeting->user;

        return new SpeakerHintService()->name(
            $segments,
            $recording->transcription_hints['speaker_hints'] ?? [],
            RecordingAudioService::namedChannels($recording) === [] ? [] : array_map('intval', $ownerChannels),
            // Never null: without a name the microphone channel could be given to someone else's caption.
            Str::trimToNull(trim(($owner?->firstname ?? '') . ' ' . ($owner?->lastname ?? '')))
                ?? Str::trimToNull($owner?->displayname)
                ?? self::OWNER_FALLBACK_NAME,
        );
    }
}
