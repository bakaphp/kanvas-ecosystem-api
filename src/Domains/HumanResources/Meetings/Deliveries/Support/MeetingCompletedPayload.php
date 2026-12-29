<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Support;

use Kanvas\HumanResources\Meetings\Models\Meeting;

/**
 * The `meeting.completed` body every outgoing webhook sends: the owner's own (`webhook_meeting`)
 * and the company's signed one. Only a meeting whose enhanced note is written has one.
 */
final class MeetingCompletedPayload
{
    public const string EVENT = 'meeting.completed';

    public function __construct(
        private readonly Meeting $meeting,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeTranscript): array
    {
        $meeting = $this->meeting;
        $document = new MeetingDeliveryDocument($meeting);
        $insights = $meeting->insights()->first();

        return [
            'event' => self::EVENT,
            'meeting' => [
                'id' => $meeting->getId(),
                'uuid' => $meeting->uuid,
                'title' => $meeting->title,
                'started_at' => $meeting->started_at?->toIso8601String(),
                'ended_at' => $meeting->ended_at?->toIso8601String(),
                'url' => $document->url(),
            ],
            'report' => $document->report(),
            'insights' => $insights?->only([
                'headline',
                'overview',
                'key_points',
                'decisions',
                'key_questions',
                'chapters',
                'sentiment',
                'score',
            ]),
            'action_items' => $meeting->actionItems()
                ->get()
                ->map
                ->only(['id', 'text', 'owner', 'due_at', 'at_ms', 'is_done'])
                ->all(),
            'transcript' => $includeTranscript ? $document->plainTimestampedTranscript() : null,
        ];
    }
}
