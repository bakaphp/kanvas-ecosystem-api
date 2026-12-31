<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\DealerAppCenter;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\Connectors\DealerAppCenter\Actions\ImportPublisherVehiclesAction;
use Kanvas\Connectors\DealerAppCenter\Actions\PushVehicleToDealerAction;
use Kanvas\Connectors\DealerAppCenter\Enums\ConfigurationEnum;
use Kanvas\Connectors\DealerAppCenter\Services\PublisherVehicleFeedService;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Users\Models\UserCompanyApps;
use Throwable;

/**
 * Rebuilds a dealer-api publisher's inventory in Kanvas from the `mydealer` database: the vehicles
 * the publisher's site shows, one import run per dealer company, each closed so what the feed no
 * longer carries is unpublished.
 */
class ImportPublisherVehiclesCommand extends Command
{
    use KanvasJobsTrait;

    private const string ROOFTOP_SETTING = 'DEALER_LEGACY_ROOFTOP';

    private bool $hadFailures = false;

    protected $signature = 'kanvas-connectors:dealer-app-center-import-vehicles
        {app_id : Kanvas app id}
        {--publisher=57 : dealer-api publisher id whose feed is imported}
        {--all-inventory : Every active vehicle with a price and a real photo, not only the publisher\'s feed}
        {--company=* : Limit to these Kanvas company ids (repeatable)}
        {--channel=* : Also publish in this channel id or slug, besides each company\'s default channel (repeatable)}
        {--media-url= : dealer-api VEHICLE_MEDIA_URL; defaults to the app setting}
        {--force : Unpublish what is missing even when most of the catalog is (first clean-up run)}
        {--include-empty : Also sweep mapped companies with no vehicle in the feed (unpublishes their vehicles)}
        {--dry-run : Map and report without writing}';

    protected $description = 'Import a dealer-api publisher\'s vehicles from the mydealer database';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $mediaUrlSetting = ConfigurationEnum::VEHICLE_MEDIA_URL->value;
        $mediaUrl = Str::trimToNull($this->option('media-url')) ?? Str::trimToNull($app->get($mediaUrlSetting));

        if ($mediaUrl === null) {
            $this->error("No photo base URL: pass --media-url or set the {$mediaUrlSetting} app setting.");

            return self::FAILURE;
        }

        $dealerDb = PushVehicleToDealerAction::resolveDealerConnection();
        $companyIdsByRooftop = $this->companyIdsByRooftop($app);

        $vehicles = new PublisherVehicleFeedService(
            db: $dealerDb,
            mediaUrl: $mediaUrl,
            publisherId: (int) $this->option('publisher'),
            allInventory: (bool) $this->option('all-inventory'),
            withoutPhotosRooftopIds: $this->rooftopsWithSetting(
                $companyIdsByRooftop,
                ConfigurationEnum::LIST_VEHICLES_WITHOUT_PHOTOS
            ),
            withoutPriceRooftopIds: $this->rooftopsWithSetting(
                $companyIdsByRooftop,
                ConfigurationEnum::LIST_VEHICLES_WITHOUT_PRICE
            ),
        )->vehicles();
        $feed = PublisherVehicleFeedService::keepLatestPerVin($vehicles);
        $byRooftop = $feed->groupBy('rooftop_id');

        $this->info(sprintf(
            'Feed: %d vehicles from %d rooftops (%d duplicate VINs dropped).',
            $feed->count(),
            $byRooftop->count(),
            $vehicles->count() - $feed->count()
        ));

        $this->reportUnmappedRooftops(
            $byRooftop,
            $companyIdsByRooftop,
            $dealerDb->table('rooftops')->pluck('name', 'id')
        );

        $onlyCompanies = array_map('intval', $this->option('company'));
        $rows = [];

        foreach ($companyIdsByRooftop as $rooftopId => $companyIds) {
            if ($onlyCompanies !== []) {
                $companyIds = array_values(array_intersect($companyIds, $onlyCompanies));
            }

            $feedVehicles = $byRooftop->get($rooftopId, collect());

            if ($companyIds === [] || ($feedVehicles->isEmpty() && ! $this->option('include-empty'))) {
                continue;
            }

            if (count($companyIds) > 1) {
                $this->warn(sprintf(
                    'Rooftop %d maps to companies %s; pick one with --company.',
                    $rooftopId,
                    implode(', ', $companyIds)
                ));

                continue;
            }

            $rows[] = $this->importCompany(
                $app,
                Companies::getById($companyIds[0]),
                $rooftopId,
                $feedVehicles
            );
        }

        $this->table(
            ['Rooftop', 'Company', 'Feed', 'Imported', 'Skipped', 'Failed', 'Run', 'Unpublished', 'Note'],
            $rows
        );

        return $this->hadFailures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, list<int>> rooftop id => company ids on this app
     */
    protected function companyIdsByRooftop(Apps $app): array
    {
        $companiesInApp = UserCompanyApps::query()
            ->where('apps_id', $app->getId())
            ->distinct()
            ->pluck('companies_id')
            ->flip();

        $map = [];
        CompaniesSettings::query()
            ->where('name', self::ROOFTOP_SETTING)
            ->where('is_deleted', 0)
            ->get(['companies_id', 'value'])
            ->filter(fn (CompaniesSettings $setting) => $companiesInApp->has($setting->companies_id))
            ->each(function (CompaniesSettings $setting) use (&$map): void {
                $map[(int) $setting->value][] = (int) $setting->companies_id;
            });

        return $map;
    }

    /**
     * @param array<int, list<int>> $companyIdsByRooftop
     *
     * @return list<int>
     */
    protected function rooftopsWithSetting(array $companyIdsByRooftop, ConfigurationEnum $setting): array
    {
        $companies = Companies::query()
            ->whereIn('id', array_merge(...array_values($companyIdsByRooftop)))
            ->get()
            ->filter(fn (Companies $company) => $company->getBool($setting->value))
            ->modelKeys();

        return array_keys(array_filter(
            $companyIdsByRooftop,
            fn (array $companyIds) => array_intersect($companyIds, $companies) !== []
        ));
    }

    /**
     * @param Collection<int|string, Collection<int, array<string, mixed>>> $byRooftop
     * @param array<int, list<int>> $companyIdsByRooftop
     * @param Collection<int|string, string|null> $rooftopNames
     */
    protected function reportUnmappedRooftops(
        Collection $byRooftop,
        array $companyIdsByRooftop,
        Collection $rooftopNames
    ): void {
        $unmapped = $byRooftop->reject(
            fn (Collection $vehicles, int|string $rooftopId) => isset($companyIdsByRooftop[(int) $rooftopId])
        );

        if ($unmapped->isEmpty()) {
            return;
        }

        $this->warn(sprintf(
            '%d rooftops (%d vehicles) have no company with %s on this app and are not imported:',
            $unmapped->count(),
            $unmapped->sum(fn (Collection $vehicles) => $vehicles->count()),
            self::ROOFTOP_SETTING
        ));

        $this->table(
            ['Rooftop', 'Name', 'Vehicles'],
            $unmapped
                ->map(fn (Collection $vehicles, int|string $rooftopId) => [
                    $rooftopId,
                    $rooftopNames[$rooftopId] ?? '',
                    $vehicles->count(),
                ])
                ->sortByDesc(2)
                ->values()
                ->all()
        );
    }

    /**
     * @param Collection<int, array<string, mixed>> $vehicles
     *
     * @return list<int|string>
     */
    protected function importCompany(
        Apps $app,
        Companies $company,
        int $rooftopId,
        Collection $vehicles
    ): array {
        $row = [$rooftopId, $company->getId() . ' ' . $company->name, $vehicles->count()];

        $channel = Channels::getDefault($company, $app);
        $warehouse = Warehouses::getDefault($company, $app);
        $user = $company->user;
        $alsoPublishIn = $this->extraChannels($app, $company);

        $missing = match (true) {
            $channel === null => 'no default channel',
            $warehouse === null => 'no default warehouse',
            $user === null => 'no owner',
            in_array(null, $alsoPublishIn, true) => 'a --channel is not on this company',
            default => null,
        };

        if ($missing !== null) {
            return [...$row, 0, 0, 0, '', 0, $missing];
        }

        // The channel step records price history as the logged-in user, as the queued importer does.
        Auth::setUser($user);
        if ($company->branch !== null) {
            $this->overwriteAppServiceLocation($company->branch);
        }

        try {
            $result = new ImportPublisherVehiclesAction(
                app: $app,
                company: $company,
                user: $user,
                channel: $channel,
                warehouse: $warehouse,
                vehicles: $vehicles,
                alsoPublishIn: $alsoPublishIn,
                force: (bool) $this->option('force'),
                dryRun: (bool) $this->option('dry-run'),
            )->execute();
        } catch (Throwable $e) {
            $this->hadFailures = true;

            return [...$row, 0, 0, 0, '', 0, $e->getMessage()];
        }

        $this->hadFailures = $this->hadFailures || $result['failed'] !== [];

        $dryRun = (bool) $this->option('dry-run');
        $skipped = collect($result['skipped']);
        $notes = $skipped
            ->map(fn (array $vins, string $reason) => $reason . ': ' . implode(' ', $vins))
            ->values()
            ->merge(
                collect($result['failed'])->map(fn (string $error, string $vin) => $vin . ': ' . Str::limit($error, 80))
            )
            ->push($result['skipped_reason'])
            ->push(match (true) {
                $result['channel_published'] => ($dryRun ? 'would publish' : 'published') . ' the default channel',
                ! $channel->is_published => 'default channel is unpublished: the site shows price 0',
                default => null,
            });

        return [
            ...$row,
            $result['imported'],
            $skipped->sum(fn (array $vins) => count($vins)),
            count($result['failed']),
            $result['run_status'] ?? ($dryRun ? 'dry-run' : ''),
            $result['unpublished'] + $result['orphans_unpublished'],
            $notes->filter()->implode("\n"),
        ];
    }

    /**
     * @return list<Channels|null> null for a --channel this company cannot reach
     */
    protected function extraChannels(Apps $app, Companies $company): array
    {
        return array_map(
            fn (string $channel) => Channels::query()
                ->fromApp($app)
                ->whereIn('companies_id', [$company->getId(), 0])
                ->where(ctype_digit($channel) ? 'id' : 'slug', $channel)
                ->notDeleted()
                ->orderByDesc('companies_id')
                ->first(),
            array_filter(array_map('trim', $this->option('channel')))
        );
    }
}
