<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Notes\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Deliveries\Actions\DeliverMeetingToDefaultTargetAction;
use Kanvas\HumanResources\Meetings\Events\Actions\AnnounceMeetingNotesReadyAction;
use Kanvas\HumanResources\Meetings\Notes\Agents\MeetingNotesAgent;
use Kanvas\HumanResources\Meetings\Notes\DataTransferObject\MeetingNote as MeetingNoteData;
use Kanvas\HumanResources\Meetings\Notes\Enums\MeetingNoteKindEnum;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingNote;
use Kanvas\HumanResources\Meetings\Notes\Services\MeetingNotesAgentService;
use Kanvas\HumanResources\Meetings\Notes\Support\MeetingInsightsReply;
use Kanvas\HumanResources\Meetings\Templates\Services\MeetingNoteTemplateService;
use Kanvas\HumanResources\Meetings\Transcripts\Enums\MeetingTranscriptStatusEnum;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscriptSegment;
use Kanvas\HumanResources\Meetings\Usage\Actions\RecordMeetingUsageAction;
use Kanvas\HumanResources\Meetings\Usage\Enums\MeetingUsageKindEnum;
use NeuronAI\Chat\Messages\Message;

class GenerateMeetingNotesAction
{
    /**
     * @param MeetingNotesAgent|null $handler a ready agent, so a test runs without a live provider
     */
    public function __construct(
        protected readonly MeetingTranscript $transcript,
        protected readonly ?MeetingNotesAgent $handler = null,
    ) {
    }

    /**
     * Writes the meeting's enhanced note from this transcript, replacing the one written from an
     * earlier version. The person's manual note is never touched; it is handed to the agent as what
     * they cared about.
     *
     * Null when a newer transcript version exists: its own job writes the note, and a late or retried
     * job for this one must not put the older text back.
     */
    public function execute(): ?MeetingNote
    {
        if ($this->transcript->status !== MeetingTranscriptStatusEnum::COMPLETED) {
            throw new ValidationException('Transcript ' . $this->transcript->getId() . ' is not completed');
        }

        $meeting = $this->transcript->meeting;

        if ($this->isSuperseded()) {
            return null;
        }

        $handler = $this->handler ?? new MeetingNotesAgentService()->handlerFor($meeting);
        $handler->onReply(fn (?Message $reply) => new RecordMeetingUsageAction(
            meeting: $meeting,
            kind: MeetingUsageKindEnum::NOTES,
            provider: $handler->providerName(),
            model: $handler->resolvedModelName(),
            reply: $reply,
            transcript: $this->transcript,
        )->execute());
        $body = $handler->write($this->brief(), 'meeting-notes-' . $this->transcript->getId());

        // Again after the call: a newer version can complete while the model writes.
        if ($this->isSuperseded()) {
            return null;
        }

        if ($body === '') {
            throw new ValidationException('The meeting notes agent answered with nothing');
        }

        // An agent that answers in prose (a company's own, told to) still leaves its note, with no insights.
        $insights = MeetingInsightsReply::parse($body);

        if ($insights !== null && new SaveMeetingInsightsAction($this->transcript, $insights)->execute() === null) {
            return null;
        }

        // The report of an older version would otherwise stand next to a note that no longer says it.
        if ($insights === null) {
            $meeting->insights()->where('meeting_transcripts_id', '<', $this->transcript->getId())->delete();
        }

        $note = new SaveMeetingNoteAction(
            new MeetingNoteData(
                meeting: $meeting,
                body: $insights !== null ? MeetingInsightsReply::toMarkdown($insights) : $body,
                kind: MeetingNoteKindEnum::ENHANCED,
                transcript: $this->transcript,
            ),
        )->execute();

        // To the company's default target, when it has one. Never throws: the note is already saved.
        new DeliverMeetingToDefaultTargetAction($meeting)->execute();

        // The owner's client and the company's webhook are told. Never throws either.
        new AnnounceMeetingNotesReadyAction($this->transcript)->execute();

        return $note;
    }

    protected function isSuperseded(): bool
    {
        return (int) $this->transcript->meeting->transcripts()->max('version') > $this->transcript->version;
    }

    protected function brief(): string
    {
        $meeting = $this->transcript->meeting;
        $brief = 'Meeting: ' . $meeting->title;

        if ($meeting->started_at !== null) {
            $brief .= "\nHeld: " . $meeting->started_at->toDateTimeString() . ' UTC';
        }

        $manual = $meeting->notes()->where('kind', MeetingNoteKindEnum::MANUAL->value)->first();

        if ($manual !== null && trim($manual->body) !== '') {
            $brief .= "\n\nThe person's own notes:\n" . trim($manual->body);
        }

        // What the meeting's template asks the report to dwell on: the company's text, so it rides in the brief.
        $brief .= new MeetingNoteTemplateService()->briefSection($meeting);

        return $brief . "\n\nTranscript:\n" . $this->transcriptText();
    }

    /**
     * One line per segment, `[t=12s] Name: text`; the mark is left out of a segment with no time.
     */
    protected function transcriptText(): string
    {
        $names = $this->transcript->speakerNames();

        return $this->transcript->segments()
            ->orderBy('position')
            ->get()
            ->map(function (MeetingTranscriptSegment $segment) use ($names): string {
                $mark = $segment->start_ms !== null ? '[t=' . intdiv($segment->start_ms, 1000) . 's] ' : '';
                $name = $names[$segment->meeting_transcript_speakers_id] ?? null;

                return $mark . ($name !== null ? $name . ': ' : '') . $segment->text;
            })
            ->implode("\n");
    }
}
