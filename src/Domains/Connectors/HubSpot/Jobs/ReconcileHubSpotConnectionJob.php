<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Actions\LinkHubSpotPipelinesAction;
use Kanvas\Connectors\HubSpot\Actions\MirrorHubSpotOwnersAction;
use Kanvas\Connectors\HubSpot\Actions\PushContactAction;
use Kanvas\Connectors\HubSpot\Actions\PushDealAction;
use Kanvas\Connectors\HubSpot\Actions\PushNoteAction;
use Kanvas\Connectors\HubSpot\Actions\UpdateHubSpotConnectionAction;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotConnectionLostException;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotNotSyncableException;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Connectors\HubSpot\Support\HubSpotRetries;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Throwable;

/**
 * Brings both sides level from the row's watermark: what HubSpot changed (events HubSpot gave up
 * retrying, our downtime, beta events that never came) and what Kanvas changed that didn't reach
 * HubSpot (pushes that failed, changes made while the customer was connecting).
 *
 * Runs hourly and once right after setup. The watermark only advances when HubSpot itself didn't
 * fail, so an outage is caught up after, not skipped. A record HubSpot refuses on its merits (a
 * pipeline it has no room for) doesn't hold the watermark back. The watermark moves once the work is
 * queued, not done: a queued sync that runs out of tries leaves itself in HubSpotRetries for the
 * next run.
 */
final class ReconcileHubSpotConnectionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    private const int OVERLAP_MINUTES = 10;

    private const int SEARCH_CAP = 9_900;

    public int $tries = 1;

    public int $timeout = 3_600;

    private bool $hubSpotFailed = false;

    private bool $connectionLost = false;

    public function __construct(
        public readonly IntegrationsCompany $integrationCompany,
        public readonly Apps $app,
    ) {
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $integrationCompany = $this->integrationCompany->refresh();

        if ($integrationCompany->getSyncState() !== SyncStateEnum::SYNCED->value) {
            return;
        }

        $startedAt = now();
        $watermark = $integrationCompany->config[ConnectionConfigEnum::WATERMARK->value]
            ?? $integrationCompany->created_at
            ?? $startedAt;
        $since = Carbon::parse($watermark)->subMinutes(self::OVERLAP_MINUTES);
        $connection = HubSpotConnection::of($integrationCompany);

        $this->attempt(fn () => new MirrorHubSpotOwnersAction($connection->client)->execute());
        $this->attempt(fn () => new LinkHubSpotPipelinesAction($connection)->execute());

        $integrationCompany->refresh();

        $this->pullFromHubSpot($connection, $since);
        $this->pushLeads($connection, $integrationCompany, $since);
        $this->pushPeople($connection, $since);
        $this->pushNotes($connection, $integrationCompany, $since);

        if (! $this->hubSpotFailed) {
            new UpdateHubSpotConnectionAction(
                $integrationCompany,
                [ConnectionConfigEnum::WATERMARK->value => $startedAt->toIso8601String()],
            )->execute();
        }
    }

    private function pullFromHubSpot(HubSpotConnection $connection, Carbon $since): void
    {
        $this->retryGivenUp($connection);

        $types = [
            ...($connection->readsCompanies() ? [ObjectTypeEnum::COMPANY] : []),
            ObjectTypeEnum::DEAL,
            ObjectTypeEnum::CONTACT,
            ...ObjectTypeEnum::activities(),
        ];

        foreach ($types as $type) {
            $this->attempt(function () use ($connection, $type, $since): void {
                foreach ($this->modifiedSince($connection, $type, $since) as $objectId) {
                    SyncHubSpotObjectJob::dispatch(
                        $connection->integrationCompany,
                        $this->app,
                        $connection->hubId(),
                        $type->value,
                        $objectId
                    );
                }
            });
        }
    }

    /**
     * What earlier jobs gave up on (HubSpotRetries) is queued again; a job that fails again puts it back.
     */
    private function retryGivenUp(HubSpotConnection $connection): void
    {
        $retries = new HubSpotRetries($connection->integrationCompany, $connection->hubId())->take();

        foreach ($retries as $item) {
            $id = (string) $item['id'];

            if (isset($item['archive'])) {
                ArchiveHubSpotRecordJob::dispatch(
                    $connection->integrationCompany,
                    $this->app,
                    $connection->hubId(),
                    (string) $item['archive'],
                    $id
                );

                continue;
            }

            SyncHubSpotObjectJob::dispatch(
                $connection->integrationCompany,
                $this->app,
                $connection->hubId(),
                (string) ($item['type'] ?? ''),
                $id,
                array_values((array) ($item['events'] ?? []))
            );
        }
    }

    /**
     * Ids changed since `$since`, through search. Search stops at 10,000 results, so the window moves
     * forward to the last record seen and the search starts over.
     *
     * @return list<string>
     */
    private function modifiedSince(HubSpotConnection $connection, ObjectTypeEnum $type, Carbon $since): array
    {
        $property = $type === ObjectTypeEnum::CONTACT ? 'lastmodifieddate' : 'hs_lastmodifieddate';
        $from = $since->getTimestampMs();
        $ids = [];

        do {
            $after = null;
            $seen = 0;
            $lastModified = $from;

            do {
                $page = $connection->client->post('/crm/v3/objects/' . $type->apiName() . '/search', [
                    'filterGroups' => [[
                        'filters' => [['propertyName' => $property, 'operator' => 'GTE', 'value' => (string) $from]],
                    ]],
                    'sorts' => [['propertyName' => $property, 'direction' => 'ASCENDING']],
                    'properties' => [$property],
                    'limit' => 100,
                    ...($after !== null ? ['after' => $after] : []),
                ], idempotent: true);

                foreach ((array) ($page['results'] ?? []) as $result) {
                    $ids[] = (string) $result['id'];
                    $modified = $result['properties'][$property] ?? null;
                    $lastModified = $modified !== null ? Carbon::parse($modified)->getTimestampMs() : $lastModified;
                    $seen++;
                }

                $after = $page['paging']['next']['after'] ?? null;
            } while ($after !== null && $seen < self::SEARCH_CAP);

            $moreAfterCap = $after !== null && $lastModified > $from;
            $from = $lastModified;
        } while ($moreAfterCap);

        return array_values(array_unique($ids));
    }

    private function pushLeads(
        HubSpotConnection $connection,
        IntegrationsCompany $integrationCompany,
        Carbon $since
    ): void {
        $unlinked = array_map('intval', array_keys(HubSpotPipelines::unlinked($integrationCompany)));

        Lead::query()
            ->fromCompany($connection->company->getId())
            ->fromApp($this->app)
            ->notDeleted()
            ->where('updated_at', '>=', $since)
            ->when(
                $unlinked !== [],
                fn ($query) => $query->where(
                    fn ($query) => $query->whereNull('pipeline_id')->orWhereNotIn('pipeline_id', $unlinked)
                )
            )
            ->chunkById(100, function ($leads) use ($integrationCompany): void {
                foreach ($leads as $lead) {
                    $this->attempt(fn () => new PushDealAction($lead, $integrationCompany)->execute());
                }
            });
    }

    private function pushPeople(HubSpotConnection $connection, Carbon $since): void
    {
        People::query()
            ->fromCompany($connection->company->getId())
            ->fromApp($this->app)
            ->where('updated_at', '>=', $since)
            ->chunkById(100, function ($people) use ($connection): void {
                foreach ($people as $person) {
                    $this->attempt(fn () => new PushContactAction($person, $connection->client)->execute());
                }
            });
    }

    private function pushNotes(
        HubSpotConnection $connection,
        IntegrationsCompany $integrationCompany,
        Carbon $since
    ): void {
        $notesType = MessageTypeService::getOrCreate($this->app, LeadMessageTypeEnum::NOTES->value);

        Message::query()
            ->fromCompany($connection->company->getId())
            ->fromApp($this->app)
            ->where('message_types_id', $notesType->getId())
            ->where('is_public', 1)
            ->where('is_locked', 0)
            ->where('created_at', '>=', $since)
            ->chunkById(100, function ($messages) use ($integrationCompany): void {
                foreach ($messages as $message) {
                    $lead = $message->entity(Lead::class);

                    if ($lead instanceof Lead) {
                        $this->attempt(fn () => new PushNoteAction($message, $lead, $integrationCompany)->execute());
                    }
                }
            });
    }

    /**
     * One record failing never stops the run. A failure on HubSpot's side (5xx, 429, no connection)
     * holds the watermark back; a refusal on the record's merits doesn't. A lost connection ends the
     * run: every further call would only ask HubSpot for a token it already refused.
     */
    private function attempt(callable $operation): void
    {
        if ($this->connectionLost) {
            return;
        }

        try {
            $operation();
        } catch (HubSpotNotSyncableException) {
        } catch (HubSpotConnectionLostException) {
            $this->connectionLost = true;
            $this->hubSpotFailed = true;
        } catch (HubSpotApiException $e) {
            if ($e->status === 429 || $e->status >= 500) {
                $this->hubSpotFailed = true;
            }

            report($e);
        } catch (ConnectionException $e) {
            $this->hubSpotFailed = true;
            report($e);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
