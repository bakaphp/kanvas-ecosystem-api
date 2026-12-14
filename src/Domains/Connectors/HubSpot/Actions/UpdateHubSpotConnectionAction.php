<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Closure;
use Illuminate\Support\Facades\DB;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;

/**
 * Writes what the connection learns after the row was saved (account, state, watermark). Merges into
 * the row's config under a row lock, so a save and the setup job never overwrite each other's keys.
 * A closure gets the config as it is under that lock, for a change that depends on it.
 */
final class UpdateHubSpotConnectionAction
{
    /**
     * @param array<string, mixed>|Closure(array<string, mixed>): array<string, mixed> $values
     */
    public function __construct(
        private readonly IntegrationsCompany $integrationCompany,
        private readonly array|Closure $values,
        private readonly ?StatusEnum $status = null,
    ) {
    }

    public function execute(): IntegrationsCompany
    {
        return DB::connection($this->integrationCompany->getConnectionName())
            ->transaction(fn (): IntegrationsCompany => $this->merge());
    }

    private function merge(): IntegrationsCompany
    {
        /** @var IntegrationsCompany $row */
        $row = IntegrationsCompany::query()
            ->whereKey($this->integrationCompany->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $config = is_array($row->config) ? $row->config : [];
        $values = $this->values instanceof Closure ? ($this->values)($config) : $this->values;

        $row->config = [...$config, ...$values];

        if ($this->status !== null) {
            $row->status_id = Status::getDefaultStatusByName($this->status->value)->getId();
        }

        $row->saveOrFail();

        return $row;
    }
}
