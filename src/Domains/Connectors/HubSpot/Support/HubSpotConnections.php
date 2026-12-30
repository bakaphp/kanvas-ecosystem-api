<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\Integrations;

/**
 * The `integration_companies` rows of the HubSpot integration.
 */
final class HubSpotConnections
{
    public static function integration(): Integrations
    {
        return Integrations::query()
            ->where('name', IntegrationsEnum::HUBSPOT->value)
            ->where('apps_id', 0)
            ->notDeleted()
            ->firstOrFail();
    }

    public static function forCompany(AppInterface $app, CompanyInterface $company): ?IntegrationsCompany
    {
        return self::rows()
            ->where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->orderBy('id')
            ->first();
    }

    /**
     * @return Collection<int, IntegrationsCompany>
     */
    public static function all(): Collection
    {
        return self::rows()->orderBy('id')->get();
    }

    /**
     * @return Collection<int, IntegrationsCompany>
     */
    public static function synced(): Collection
    {
        return self::all()->filter(
            fn (IntegrationsCompany $row): bool => $row->getSyncState() === SyncStateEnum::SYNCED->value
        );
    }

    /**
     * The row connected to this HubSpot account, which its events belong to.
     */
    public static function forHub(int $hubId): ?IntegrationsCompany
    {
        return self::firstOnHub(self::rows(), $hubId);
    }

    /**
     * Every app's row of the company: the tokens are the company's, so losing them disconnects all of them.
     *
     * @return Collection<int, IntegrationsCompany>
     */
    public static function allForCompany(CompanyInterface $company): Collection
    {
        return self::rows()->where('companies_id', $company->getId())->get();
    }

    /**
     * The other row already connected to this HubSpot account. One account belongs to one Kanvas
     * company: inbound events are routed by account, so two rows would split them.
     *
     * Matched in PHP rather than by JSON path, so one row whose config is not valid JSON cannot fail
     * the check for everyone.
     */
    public static function claimingHub(int $hubId, IntegrationsCompany $except): ?IntegrationsCompany
    {
        return self::firstOnHub(self::rows()->whereKeyNot($except->getKey()), $hubId);
    }

    /**
     * The HubSpot account the row is connected to, or 0 before consent.
     */
    public static function hubIdOf(IntegrationsCompany $row): int
    {
        return self::hubIdIn(is_array($row->config) ? $row->config : []);
    }

    /**
     * @param array<string, mixed> $config a row's config
     */
    public static function hubIdIn(array $config): int
    {
        return (int) ($config[ConnectionConfigEnum::HUB_ID->value] ?? 0);
    }

    /**
     * Whether the row, as just read, is still connected to the account a queued job was made for. A
     * company that reconnects to another account keeps its row, and a HubSpot id means nothing in
     * another account: a deletion queued for the old one would delete an unrelated record in the new one.
     */
    public static function stillOn(IntegrationsCompany $row, int $hubId): bool
    {
        return $hubId !== 0 && self::hubIdOf($row) === $hubId;
    }

    private static function firstOnHub(Builder $rows, int $hubId): ?IntegrationsCompany
    {
        return $rows->orderBy('id')
            ->get()
            ->first(fn (IntegrationsCompany $row): bool => self::hubIdOf($row) === $hubId);
    }

    private static function rows(): Builder
    {
        return IntegrationsCompany::query()
            ->where('integrations_id', self::integration()->getId())
            ->notDeleted();
    }
}
