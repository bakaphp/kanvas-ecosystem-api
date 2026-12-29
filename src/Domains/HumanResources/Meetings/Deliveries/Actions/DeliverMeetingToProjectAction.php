<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryDocument;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryTargets;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\NervousSystem\Project\Actions\IngestToProjectAction;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Throwable;

/**
 * Through the project's own ingest funnel, the one its webhook and the orchestrator use: the meeting
 * lands on the project's channel as a message from the meeting's owner and the PM is woken once. The
 * funnel refuses content the project already has, so a meeting the orchestrator routed there first
 * is answered as a duplicate too.
 */
class DeliverMeetingToProjectAction
{
    public function __construct(
        protected readonly MeetingDelivery $delivery,
    ) {
    }

    public function execute(): MeetingDelivery
    {
        $meeting = $this->delivery->meeting;
        $project = MeetingDeliveryTargets::project($meeting, $this->delivery->target_id);
        $document = new MeetingDeliveryDocument($meeting);

        $withTranscript = $this->delivery->include_transcript && $document->hasTranscript();
        $file = $withTranscript ? $this->store($meeting, $document) : null;

        $ingest = new IngestToProjectAction(
            project: $project,
            type: ProjectIngestTypeEnum::TRANSCRIPT,
            content: $document->full($withTranscript),
            author: $meeting->user,
            // The message is also what wakes the project's agent, as the project owner and with its
            // tools, so it opens by saying what a meeting is. A transcript buries the thread it lands
            // on: with the file stored the message is the report.
            body: MeetingDeliveryDocument::NOT_AN_INSTRUCTION . "\n\n" . ($file !== null
                ? $document->summary() . sprintf(
                    "\n\nFull transcript: attached file \"%s\" (filesystem_id %d)",
                    $file->name,
                    $file->getId()
                )
                : $document->full($withTranscript)),
            storedFiles: $file !== null ? [$file] : [],
            outsideContent: true,
        );
        $message = $ingest->execute();

        return $ingest->wasDuplicate()
            ? $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DUPLICATE,
                sprintf('Project "%s" already had this meeting; nothing was posted.', $project->title),
                (int) $message->getId(),
            )
            : $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DELIVERED,
                sprintf('Posted on the channel of project "%s".', $project->title),
                (int) $message->getId(),
                $file?->getId(),
            );
    }

    /**
     * Null keeps the transcript in the message: storage refused the file.
     */
    protected function store(Meeting $meeting, MeetingDeliveryDocument $document): ?Filesystem
    {
        try {
            return new FilesystemServices($meeting->app, $meeting->company)->uploadContents(
                $document->full(includeTranscript: true),
                $document->fileName('md'),
                $meeting->user
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
