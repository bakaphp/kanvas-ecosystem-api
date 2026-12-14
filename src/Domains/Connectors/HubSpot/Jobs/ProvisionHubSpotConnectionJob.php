<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Actions\EnsureHubSpotEventsReceiverAction;
use Kanvas\Connectors\HubSpot\Actions\EnsureHubSpotStatusesAction;
use Kanvas\Connectors\HubSpot\Actions\LinkHubSpotPipelinesAction;
use Kanvas\Connectors\HubSpot\Actions\MirrorHubSpotOwnersAction;
use Kanvas\Connectors\HubSpot\Actions\UpdateHubSpotConnectionAction;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Rules\Actions\EnsureIntegrationDefaultRulesAction;
use Throwable;

/**
 * Everything a company's HubSpot connection needs after consent, in this order:
 *
 * 1. the events receiver, then the account id: routing is live from the account id on, and always
 *    finds a receiver;
 * 2. owners, pipelines (both ways) and the won / lost statuses, which every synced record needs;
 * 3. activation: the row turns ACTIVE and `synced`, and the push rules are created;
 * 4. the replay: a reconciler run from the row's creation (or from where a lost connection stopped),
 *    so nothing changed in Kanvas while the customer was connecting is lost.
 *
 * Each step is idempotent, so a retry resumes. Importing HubSpot's existing records is the customer's
 * click, never this job's.
 */
final class ProvisionHubSpotConnectionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120];

    public function __construct(
        public readonly IntegrationsCompany $integrationCompany,
        public readonly Apps $app,
        public readonly Users $user,
        public readonly int $hubId,
    ) {
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        // Checked again: another company may have finished connecting the same account meanwhile.
        if (HubSpotConnections::claimingHub($this->hubId, $this->integrationCompany) !== null) {
            $this->markFailed();

            return;
        }

        new EnsureHubSpotEventsReceiverAction($this->integrationCompany, $this->app, $this->user)->execute();

        $integrationCompany = new UpdateHubSpotConnectionAction(
            $this->integrationCompany,
            [ConnectionConfigEnum::HUB_ID->value => $this->hubId],
        )->execute();
        $connection = HubSpotConnection::of($integrationCompany);

        new MirrorHubSpotOwnersAction($connection->client)->execute();
        $integrationCompany = new LinkHubSpotPipelinesAction($connection)->execute();
        new EnsureHubSpotStatusesAction($this->app, $connection->company)->execute();

        $watermark = $integrationCompany->config[ConnectionConfigEnum::WATERMARK->value]
            ?? Carbon::parse($integrationCompany->created_at ?? now())->toIso8601String();

        $integrationCompany = new UpdateHubSpotConnectionAction(
            $integrationCompany,
            [
                ConnectionConfigEnum::SYNC_STATE->value => SyncStateEnum::SYNCED->value,
                ConnectionConfigEnum::WATERMARK->value => $watermark,
            ],
            StatusEnum::ACTIVE,
        )->execute();

        new EnsureIntegrationDefaultRulesAction($integrationCompany, $this->app, $this->user)->execute();

        ReconcileHubSpotConnectionJob::dispatch($integrationCompany, $this->app);
    }

    public function failed(Throwable $exception): void
    {
        $this->markFailed();
    }

    private function markFailed(): void
    {
        new UpdateHubSpotConnectionAction(
            $this->integrationCompany,
            [ConnectionConfigEnum::SYNC_STATE->value => SyncStateEnum::SETUP_FAILED->value],
            StatusEnum::FAILED,
        )->execute();
    }
}
