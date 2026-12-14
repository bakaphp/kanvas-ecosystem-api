<?php

declare(strict_types=1);

namespace App\Console\Commands\Communication;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Communication\Contracts\CommunicationCarrier;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\DeliveryEvent;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Communication\Support\ProviderRegistry;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

/**
 * Fills what the reports read on sends made before they existed, then rebuilds the daily totals.
 * Outcomes are recomputed from each delivery's stored events, so a second run writes the same thing.
 * Organizations are the person's current ones: what they were at an old send was never recorded.
 *
 * A row-chunk backfill across every app with no app in scope, so no app service is bound.
 */
class BackfillCommunicationReportsCommand extends Command
{
    protected $signature = 'communication:backfill-reports
        {--chunk=500 : Rows per batch}';

    protected $description = 'Fill delivery outcomes, campaigns and organizations on sends older than the reports.';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));

        $this->info('Deliveries: ' . $this->backfillOutcomes($chunk) . ' updated.');
        $this->info('Campaign sends: ' . $this->backfillCampaigns($chunk) . ' updated.');
        $this->info('Organizations: ' . $this->backfillOrganizations($chunk) . ' rows added.');

        // The outcomes and campaigns above change what the daily totals count.
        return $this->call('communication:rebuild-daily-stats', ['--chunk' => $chunk]);
    }

    private function backfillOutcomes(int $chunk): int
    {
        $carriers = new ProviderRegistry()->all();
        $updated = 0;

        Delivery::query()
            ->whereNotNull('provider')
            ->whereIn('id', DeliveryEvent::query()->select('delivery_id'))
            ->chunkById($chunk, function (Collection $deliveries) use ($carriers, &$updated): void {
                $updated += DB::connection('workflow')->transaction(
                    fn (): int => $this->replayChunk($deliveries->modelKeys(), $carriers)
                );
            });

        return $updated;
    }

    /**
     * Locked, so an event recorded while this runs is not overwritten by a replay that missed it.
     *
     * @param list<int> $deliveryIds
     * @param array<string, class-string<CommunicationCarrier>> $carriers
     */
    private function replayChunk(array $deliveryIds, array $carriers): int
    {
        $deliveries = Delivery::query()
            ->whereKey($deliveryIds)
            ->lockForUpdate()
            ->get();
        $events = DeliveryEvent::query()
            ->whereIn('delivery_id', $deliveryIds)
            ->orderBy('id')
            ->get()
            ->groupBy('delivery_id');
        $updated = 0;

        foreach ($deliveries as $delivery) {
            $carrier = $carriers[$delivery->provider] ?? null;

            if ($carrier === null) {
                continue;
            }

            $replayed = $this->replay($delivery, $events->get($delivery->getId(), collect()), $carrier);

            if ($replayed !== []) {
                $delivery->forceFill($replayed)->saveOrFail();
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * The outcome columns as the delivery's events, applied from scratch, leave them.
     *
     * @param class-string<CommunicationCarrier> $carrier
     *
     * @return array<string, mixed> only the columns that differ from what is stored
     */
    private function replay(Delivery $delivery, iterable $events, string $carrier): array
    {
        $fresh = new Delivery();

        foreach ($events as $event) {
            $outcome = $carrier::outcomeOf((string) $event->provider_status);

            if ($outcome !== null) {
                $fresh->forceFill($fresh->outcomeChanges($outcome, $event->occurred_at ?? $event->created_at));
            }
        }

        $changes = [];

        foreach (DeliveryOutcomeEnum::cases() as $outcome) {
            $column = $outcome->column();
            $counter = $outcome->counter();

            if ($fresh->{$column}?->getTimestamp() !== $delivery->{$column}?->getTimestamp()) {
                $changes[$column] = $fresh->{$column};
            }

            if ($counter !== null && (int) $fresh->{$counter} !== (int) $delivery->{$counter}) {
                $changes[$counter] = (int) $fresh->{$counter};
            }
        }

        return $changes;
    }

    private function backfillCampaigns(int $chunk): int
    {
        $updated = 0;

        Request::query()
            ->whereNotNull('campaign_recipient_id')
            ->whereNull('lead_campaigns_id')
            ->chunkById($chunk, function (Collection $requests) use (&$updated): void {
                $campaigns = CampaignRecipient::query()
                    ->whereKey($requests->pluck('campaign_recipient_id')->unique()->all())
                    ->get(['id', 'apps_id', 'companies_id', 'lead_campaigns_id'])
                    ->keyBy('id');

                foreach ($requests as $request) {
                    $recipient = $campaigns->get($request->campaign_recipient_id);

                    // A slot from another tenant is not this send's, whatever id it carries.
                    if ($recipient === null
                        || (int) $recipient->apps_id !== (int) $request->apps_id
                        || (int) $recipient->companies_id !== (int) $request->companies_id) {
                        continue;
                    }

                    $request->forceFill(['lead_campaigns_id' => $recipient->lead_campaigns_id])->saveOrFail();
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * Only sends never snapshotted: one made since the snapshot existed is marked even when the person
     * was in no organization, and must not pick up one they joined later.
     */
    private function backfillOrganizations(int $chunk): int
    {
        $added = 0;

        Request::query()
            ->whereNull('organizations_recorded_at')
            ->chunkById($chunk, function (Collection $requests) use (&$added): void {
                $memberships = DB::connection('crm')
                    ->table('organizations_peoples as op')
                    ->join('organizations as o', 'o.id', '=', 'op.organizations_id')
                    ->whereIn('op.peoples_id', $requests->pluck('people_id')->filter()->unique()->all())
                    ->where('o.is_deleted', 0)
                    ->get(['op.peoples_id', 'op.organizations_id', 'o.apps_id', 'o.companies_id'])
                    ->groupBy('peoples_id');

                $rows = [];
                $now = Carbon::now();

                foreach ($requests as $request) {
                    foreach ($memberships->get($request->people_id, collect()) as $membership) {
                        // The same tenant check a send makes when it records them.
                        if ((int) $membership->apps_id !== (int) $request->apps_id
                            || (int) $membership->companies_id !== (int) $request->companies_id) {
                            continue;
                        }

                        $rows[] = [
                            'apps_id' => $request->apps_id,
                            'companies_id' => $request->companies_id,
                            'request_id' => $request->getId(),
                            'organizations_id' => (int) $membership->organizations_id,
                            'created_at' => $now,
                        ];
                    }
                }

                DB::connection('workflow')->transaction(function () use ($rows, $requests, $now, &$added): void {
                    if ($rows !== []) {
                        $added += DB::connection('workflow')
                            ->table('communication_request_organizations')
                            ->insertOrIgnore($rows);
                    }

                    Request::query()->whereKey($requests->modelKeys())->update(['organizations_recorded_at' => $now]);
                });
            });

        return $added;
    }
}
