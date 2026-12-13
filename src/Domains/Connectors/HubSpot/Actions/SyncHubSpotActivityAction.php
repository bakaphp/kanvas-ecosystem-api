<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Mapping\ActivityRenderer;
use Kanvas\Connectors\HubSpot\Support\HubSpotAssociations;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;

/**
 * A HubSpot note, call, email, meeting or task → a note on its lead (the lead of its first linked
 * deal), or on its person when it is on no linked deal.
 *
 * The note carries the activity's id (`hubspot_engagement_id`), so it's imported once and never sent
 * back. It's created with workflows off: the push rule must not see it.
 */
final class SyncHubSpotActivityAction
{
    public function __construct(
        private readonly HubSpotConnection $connection,
        private readonly ObjectTypeEnum $type,
        private readonly string $activityId,
    ) {
    }

    public function execute(): ?Message
    {
        $existing = $this->connection->links()->find(Message::class, CustomFieldEnum::ENGAGEMENT_ID, $this->linkId());

        if ($existing instanceof Message) {
            return $existing;
        }

        try {
            $path = '/crm/v3/objects/' . $this->type->apiName() . '/' . rawurlencode($this->activityId);
            $activity = $this->connection->client->get($path, [
                'properties' => implode(',', ActivityRenderer::properties($this->type)),
                'associations' => 'deals,contacts',
            ]);
        } catch (HubSpotApiException $e) {
            if ($e->isNotFound()) {
                return null;
            }

            throw $e;
        }

        $properties = (array) ($activity['properties'] ?? []);
        $body = ActivityRenderer::render($this->type, $properties);
        $note = $this->recordOn($this->leadOf($activity), $this->personOf($activity), $body);

        if ($note instanceof Message) {
            $this->connection->links()->set($note, CustomFieldEnum::ENGAGEMENT_ID, $this->linkId());
            self::dateFromHubSpot($note, $properties);
        }

        return $note;
    }

    /**
     * The note is dated when the activity happened, not when it was synced: the feed is ordered by
     * `created_at`, and activities arrive in whatever order the webhooks and the reconciler bring them.
     *
     * @param array<string, mixed> $properties
     */
    public static function dateFromHubSpot(Message $note, array $properties): void
    {
        $occurredAt = ActivityRenderer::occurredAt($properties)?->setTimezone(config('app.timezone'));

        if ($occurredAt === null || $note->created_at?->equalTo($occurredAt)) {
            return;
        }

        $note->created_at = $occurredAt;
        $note->saveQuietly();
    }

    /**
     * Ids are unique per object type only, so the type is part of the link.
     */
    public static function linkIdFor(ObjectTypeEnum $type, string $activityId): string
    {
        return $type->value . ':' . $activityId;
    }

    private function linkId(): string
    {
        return self::linkIdFor($this->type, $this->activityId);
    }

    private function recordOn(?Lead $lead, ?People $person, string $body): ?Message
    {
        $note = match (true) {
            $lead instanceof Lead => new RecordLeadNoteAction($lead),
            $person instanceof People => new RecordPeopleNoteAction($person),
            default => null,
        };

        return $note?->execute(
            body: $body,
            tag: 'hubspot',
            actingUser: $this->connection->user,
            fromIa: false,
            isPublic: true,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
            runWorkflow: false,
        );
    }

    /**
     * @param array<string, mixed> $activity
     */
    private function leadOf(array $activity): ?Lead
    {
        foreach ($this->associated($activity, 'deals') as $dealId) {
            $lead = $this->connection->links()->find(Lead::class, CustomFieldEnum::DEAL_ID, $dealId);

            if (HubSpotLink::isLive($lead)) {
                return $lead;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $activity
     */
    private function personOf(array $activity): ?People
    {
        foreach ($this->associated($activity, 'contacts') as $contactId) {
            $person = $this->connection->links()->find(People::class, CustomFieldEnum::CONTACT_ID, $contactId);

            if (HubSpotLink::isLive($person)) {
                return $person;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $activity
     * @return list<string>
     */
    private function associated(array $activity, string $objectType): array
    {
        return HubSpotAssociations::sorted(array_map(
            fn (array $association): string => (string) ($association['id'] ?? ''),
            (array) ($activity['associations'][$objectType]['results'] ?? [])
        ));
    }
}
