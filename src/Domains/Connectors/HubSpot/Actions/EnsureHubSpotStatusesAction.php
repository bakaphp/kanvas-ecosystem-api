<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\LeadStatus;

/**
 * The lead statuses a deal's stage maps to. HubSpot keeps won and lost on the stage, and tenants name
 * their statuses freely, so the sync owns exactly two meanings: a status named Won and one named Lost
 * (reused when the app or company has them, created closed otherwise). Every other status is the
 * tenant's and never moves a stage.
 */
final class EnsureHubSpotStatusesAction
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
    ) {
    }

    /**
     * @return array{open: int, won: int, lost: int}
     */
    public function execute(): array
    {
        $map = [
            'open' => LeadStatus::getDefault($this->app, $this->company)->getId(),
            'won' => $this->closedStatus('Won'),
            'lost' => $this->closedStatus('Lost'),
        ];

        $this->company->set(ConfigurationEnum::STATUS_MAP->value, $map);

        return $map;
    }

    private function closedStatus(string $name): int
    {
        $existing = LeadStatus::query()
            ->notDeleted()
            ->whereIn('apps_id', [0, $this->app->getId()])
            ->whereIn('companies_id', [0, $this->company->getId()])
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->orderByDesc('companies_id')
            ->orderByDesc('apps_id')
            ->first();

        if ($existing instanceof LeadStatus) {
            return $existing->getId();
        }

        $status = new LeadStatus();
        $status->forceFill([
            'apps_id' => $this->app->getId(),
            'companies_id' => $this->company->getId(),
            'name' => $name,
            'is_default' => 0,
            'is_open' => false,
        ]);
        $status->saveOrFail();

        return $status->getId();
    }
}
