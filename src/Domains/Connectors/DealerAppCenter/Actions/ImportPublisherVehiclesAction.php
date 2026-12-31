<?php

declare(strict_types=1);

namespace Kanvas\Connectors\DealerAppCenter\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\DealerAppCenter\Enums\ConfigurationEnum;
use Kanvas\Connectors\DealerAppCenter\Support\Vin;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Importer\Actions\FinishProductImportAction;
use Kanvas\Inventory\Importer\Actions\ProductImporterAction;
use Kanvas\Inventory\Importer\Actions\RecordProductImportBatchAction;
use Kanvas\Inventory\Importer\DataTransferObjects\ProductImporter;
use Kanvas\Inventory\Importer\Enums\ProductImportRunStatusEnum;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Regions\Models\Regions;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * One company's share of a publisher feed: import every vehicle, then close the run so whatever
 * the feed no longer carries is unpublished and leaves the search index.
 */
class ImportPublisherVehiclesAction
{
    /**
     * @param Collection<int, array<string, mixed>> $vehicles PublisherVehicleFeedService rows of this company's rooftop
     * @param Channels $channel the company's default channel: the index reads the price from it and the run sweeps it
     * @param list<Channels> $alsoPublishIn
     */
    public function __construct(
        protected Apps $app,
        protected Companies $company,
        protected Users $user,
        protected Channels $channel,
        protected Warehouses $warehouse,
        protected Collection $vehicles,
        protected array $alsoPublishIn = [],
        protected bool $force = false,
        protected bool $dryRun = false,
    ) {
    }

    /**
     * @return array{
     *     imported: int,
     *     failed: array<string, string>,
     *     skipped: array<string, list<string>>,
     *     run_status: ?string,
     *     unpublished: int,
     *     skipped_reason: ?string,
     *     orphans_unpublished: int,
     *     channel_published: bool
     * }
     */
    public function execute(): array
    {
        $rows = [];
        $skipped = [];
        $channelIds = array_values(array_unique([
            $this->channel->getId(),
            ...array_map(fn (Channels $channel) => $channel->getId(), $this->alsoPublishIn),
        ]));

        $allowWithoutPhotos = $this->company->getBool(ConfigurationEnum::LIST_VEHICLES_WITHOUT_PHOTOS->value);
        $allowWithoutPrice = $this->company->getBool(ConfigurationEnum::LIST_VEHICLES_WITHOUT_PRICE->value);

        foreach ($this->vehicles as $vehicle) {
            $mapper = new MapVehicleToProductAction(
                vehicle: $vehicle,
                warehouseId: $this->warehouse->getId(),
                channelIds: $channelIds,
                allowWithoutPhotos: $allowWithoutPhotos,
                allowWithoutPrice: $allowWithoutPrice,
            );
            $reason = $mapper->skipReason();

            if ($reason !== null) {
                $skipped[$reason][] = $mapper->vin();

                continue;
            }

            $rows[$mapper->vin()] = $mapper->execute();
        }

        $result = [
            'imported' => 0,
            'failed' => [],
            'skipped' => $skipped,
            'run_status' => null,
            'unpublished' => 0,
            'skipped_reason' => null,
            'orphans_unpublished' => 0,
            'channel_published' => $rows !== [] && ! $this->channel->is_published,
        ];

        if ($this->dryRun) {
            $result['imported'] = count($rows);

            return $result;
        }

        // Before the import: each product is re-indexed as it is saved, and the index reads the
        // price only from a published default channel.
        if ($result['channel_published']) {
            $this->channel->update(['is_published' => 1]);
        }

        $run = new RecordProductImportBatchAction(
            $this->app,
            $this->company,
            $this->user,
            array_keys($rows),
        )->execute();

        $region = Regions::getDefault($this->company, $this->app);

        foreach ($rows as $vin => $row) {
            try {
                $product = new ProductImporterAction(
                    ProductImporter::from($row),
                    $this->company,
                    $this->user,
                    $region,
                    $this->app,
                )->execute();
                $this->rankByPhotosAndIndex($product, count($row['files']));
                $result['imported']++;
            } catch (Throwable $e) {
                $result['failed'][$vin] = $e->getMessage();
            }
        }

        $run = new FinishProductImportAction($run, $this->channel, $this->force)->execute();

        $result['run_status'] = $run->status;
        $result['unpublished'] = (int) $run->unpublished_count;
        $result['skipped_reason'] = $run->skipped_reason;

        if ($run->status === ProductImportRunStatusEnum::COMPLETED->value) {
            $result['orphans_unpublished'] = $this->unpublishVehiclesMissingFromFeed(array_keys($rows));
        }

        return $result;
    }

    /**
     * The site sorts on weight, most real photos first. Set after the import because the product and
     * variant observers rewrite weight on every save. Indexed here and not on the queue: a worker
     * reading a replica can build the record before the photos reach it.
     */
    protected function rankByPhotosAndIndex(Products $product, int $photoCount): void
    {
        Products::whereKey($product->getKey())->update(['weight' => $photoCount]);
        $product->refresh();

        if ($product->shouldBeSearchable()) {
            $product->searchableSync();
        }
    }

    /**
     * Earlier loads published vehicles without a channel, so the run's channel sweep never sees
     * them. Only products slugged with a valid VIN are vehicles; anything else the company sells,
     * and every variant the company protects from unpublishing, is not this feed's to remove.
     *
     * @param list<string> $vins
     */
    protected function unpublishVehiclesMissingFromFeed(array $vins): int
    {
        $protectedVariantIds = $this->channel->dontUnpublishVariantIds();
        $count = 0;

        Products::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('is_published', 1)
            ->where('slug', 'REGEXP', '^[A-HJ-NPR-Z0-9]{17}$')
            ->whereNotIn('slug', $vins)
            ->when(
                $protectedVariantIds !== [],
                fn (Builder $query) => $query->whereDoesntHave(
                    'variants',
                    fn (Builder $variants) => $variants->whereIn('id', $protectedVariantIds)
                )
            )
            ->chunkById(500, function (Collection $products) use (&$count): void {
                $vehicles = $products->filter(fn (Products $product) => Vin::isValid(Vin::normalize($product->slug)));

                if ($vehicles->isEmpty()) {
                    return;
                }

                Products::whereIn('id', $vehicles->modelKeys())->update(['is_published' => 0]);
                $vehicles->unsearchable();
                $count += $vehicles->count();
            });

        return $count;
    }
}
