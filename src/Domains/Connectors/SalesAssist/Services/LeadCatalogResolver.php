<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Guild\Leads\Models\LeadSource;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;

/**
 * Turns the type, status and source names a CRM reports into this company's catalog rows,
 * creating the row the first time a name is seen. A null name keeps the lead's current value:
 * CRMs that publish deltas omit what did not change, and overwriting it with nothing would wipe it.
 * Without `createMissing` an unknown name is treated like a null one and no row is created.
 * With `sharedStatuses` a shared status row is used before the company gets its own with the same name.
 */
final class LeadCatalogResolver
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly bool $createMissing = true,
        private readonly bool $sharedStatuses = false
    ) {
    }

    public function typeId(?string $name, ?int $currentId = null, ?string $description = null): int
    {
        if ($name === null) {
            return (int) ($currentId ?? 0);
        }

        if (! $this->createMissing) {
            return $this->existingId(LeadType::class, $name) ?? (int) ($currentId ?? 0);
        }

        $type = LeadType::firstOrCreate(
            [
                'apps_id' => $this->app->getId(),
                'companies_id' => $this->company->getId(),
                'name' => $name,
            ],
            [
                'description' => $description ?? $name,
                'is_active' => 1,
            ],
        );

        return $type->getId();
    }

    public function statusId(?string $name, ?int $currentId = null): int
    {
        // Leaving leads_status_id = 0 breaks the LeadObserver, which calls status()->firstOrFail()
        // on save, so with nothing to go on the fallback is the first status visible to this app,
        // including globally-seeded rows with apps_id = 0.
        if ($name === null) {
            if ($currentId !== null) {
                return $currentId;
            }

            $default = LeadStatus::query()
                ->visibleTo($this->app, $this->company)
                ->first();

            return $default?->getId() ?? 0;
        }

        if (! $this->createMissing) {
            return $this->existingId(LeadStatus::class, $name) ?? $this->statusId(null, $currentId);
        }

        if ($this->sharedStatuses) {
            return LeadStatus::firstOrCreateVisible($name, $this->app, $this->company)->getId();
        }

        $status = LeadStatus::query()->notDeleted()->firstOrCreate(
            [
                'apps_id' => $this->app->getId(),
                'companies_id' => $this->company->getId(),
                'name' => $name,
            ],
            [
                'is_default' => 0,
            ],
        );

        return $status->getId();
    }

    /**
     * With a description the row must match it too, the key CreateLeadSourceAction uses: two sources of a
     * CRM can share a name.
     */
    public function sourceId(?string $name, ?int $currentId = null, ?string $description = null): int
    {
        if ($name === null) {
            return (int) ($currentId ?? 0);
        }

        if (! $this->createMissing) {
            return $this->existingId(LeadSource::class, $name) ?? (int) ($currentId ?? 0);
        }

        $source = LeadSource::firstOrCreate(
            [
                'apps_id' => $this->app->getId(),
                'companies_id' => $this->company->getId(),
                'name' => $name,
                ...($description === null ? [] : ['description' => $description]),
            ],
            [
                'description' => $description ?? $name,
                'is_active' => 1,
            ],
        );

        return $source->getId();
    }

    /**
     * @param class-string<LeadType|LeadSource|LeadStatus> $model
     */
    private function existingId(string $model, string $name): ?int
    {
        $id = $model::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('name', $name)
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
