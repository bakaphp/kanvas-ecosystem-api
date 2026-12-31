<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\DealerAppCenter;

use Baka\Search\SearchEngineResolver;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\DealerAppCenter\Actions\ImportPublisherVehiclesAction;
use Kanvas\Connectors\DealerAppCenter\Enums\ConfigurationEnum;
use Kanvas\Connectors\DealerAppCenter\Support\Vin;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Importer\Enums\ProductImportRunStatusEnum;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Laravel\Scout\Engines\NullEngine;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Tests\Inventory\Integration\Imports\PublishesChannelVariants;
use Tests\TestCase;

/**
 * Serial: the sweep of channel-less vehicles reads every VIN-slugged product of the test company,
 * which a parallel test could be creating.
 */
#[Group('serial')]
final class ImportPublisherVehiclesActionTest extends TestCase
{
    use PublishesChannelVariants;

    public function testTheFeedUpdatesWhatItCarriesAndUnpublishesWhatItDoesNot(): void
    {
        [$channel, [$kept, $sold]] = $this->publishVariantsInANewChannel(2);
        $this->resku([$kept, $sold], fn () => $this->vin());
        $newVin = $this->vin();

        $result = $this->import($channel, [$this->vehicle($kept->sku), $this->vehicle($newVin)]);

        $this->assertSame(2, $result['imported']);
        $this->assertSame([], $result['failed']);
        $this->assertSame(ProductImportRunStatusEnum::COMPLETED->value, $result['run_status']);
        $this->assertSame(1, $result['unpublished']);
        $this->assertSame(1, $this->publishedIn($channel, $kept));
        $this->assertSame(0, $this->publishedIn($channel, $sold));

        $new = Variants::where('sku', $newVin)->fromApp(app(Apps::class))->firstOrFail();
        $this->assertSame('2021 Toyota Camry SE', $new->product->name);
        $this->assertSame(1, $this->publishedIn($channel, $new));
        $this->assertSame(
            21500.0,
            (float) $new->variantChannels()
                ->where('channels_id', $channel->getId())
                ->value('price')
        );
        $this->assertSame(1.0, (float) $new->variantWarehouses()->value('quantity'));
    }

    public function testAVehicleAnEarlierLoadLeftOutsideEveryChannelIsUnpublished(): void
    {
        [$channel, [$kept]] = $this->publishVariantsInANewChannel(1);
        $this->resku([$kept], fn () => $this->vin());

        $orphan = $this->publishedProduct($this->vin());
        // 17 characters, like a VIN, but not one.
        $notAVehicle = $this->publishedProduct('spare-parts-' . fake()->unique()->lexify('?????'));

        $result = $this->import($channel, [$this->vehicle($kept->sku)]);

        $this->assertGreaterThanOrEqual(1, $result['orphans_unpublished']);
        $this->assertSame(0, (int) $orphan->refresh()->is_published);
        $this->assertSame(1, (int) $notAVehicle->refresh()->is_published);
    }

    public function testAVehicleTheCompanyProtectsFromUnpublishingStaysPublished(): void
    {
        [$channel, [$kept, $protected]] = $this->publishVariantsInANewChannel(2);
        $this->resku([$kept, $protected], fn () => $this->vin());
        Products::where('id', $protected->products_id)->update(['slug' => $protected->sku, 'is_published' => 1]);
        $company = auth()->user()->getCurrentCompany();
        $company->set('dont_unpublish_variants', [$protected->getId()]);

        try {
            $this->import($channel, [$this->vehicle($kept->sku)]);
        } finally {
            $company->del('dont_unpublish_variants');
        }

        $this->assertSame(1, $this->publishedIn($channel, $protected));
        $this->assertSame(1, (int) Products::where('id', $protected->products_id)->value('is_published'));
    }

    public function testAnUnpublishedDefaultChannelIsPublishedWhenTheFeedHasVehicles(): void
    {
        [$channel, [$kept]] = $this->publishVariantsInANewChannel(1);
        $this->resku([$kept], fn () => $this->vin());
        $channel->update(['is_published' => 0]);

        $result = $this->import($channel, [$this->vehicle($kept->sku)]);

        $this->assertTrue($result['channel_published']);
        $this->assertSame(1, (int) $channel->refresh()->is_published);
    }

    public function testAChannelIsNotPublishedWhenEveryVehicleIsSkipped(): void
    {
        [$channel] = $this->publishVariantsInANewChannel(0);
        $channel->update(['is_published' => 0]);

        $result = $this->import($channel, [$this->vehicle('M8GDM9AXKP042788B')]);

        $this->assertFalse($result['channel_published']);
        $this->assertSame(0, (int) $channel->refresh()->is_published);
    }

    public function testAVehicleWeighsItsPhotosAndIsIndexedWithThem(): void
    {
        [$channel] = $this->publishVariantsInANewChannel(0);
        $vin = $this->vin();
        $photos = array_map(
            fn (int $i) => "https://media.example.test/dealergroups/1/vehicles/1/{$vin}-{$i}.jpg",
            range(1, 3)
        );
        $indexed = [];
        $engine = new class ($indexed) extends NullEngine {
            public function __construct(private array &$indexed)
            {
            }

            #[Override]
            public function update($models): void
            {
                foreach ($models as $model) {
                    if ($model instanceof Products) {
                        $this->indexed[] = $model->toSearchableArray();
                    }
                }
            }
        };
        $this->mock(SearchEngineResolver::class)->shouldReceive('resolveEngine')->andReturn($engine);
        // Only what the import writes itself: the queued writes are what arrived without photos.
        config(['scout.queue' => true]);
        Queue::fake();
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $before = $company->get('product_increase_weight_by_image_count');
        $company->set('product_increase_weight_by_image_count', 1);

        try {
            $this->import($channel, [[...$this->vehicle($vin), 'photos' => $photos]]);
            $this->import($channel, [[...$this->vehicle($vin), 'photos' => $photos]]);
        } finally {
            $before === null
                ? $company->del('product_increase_weight_by_image_count')
                : $company->set('product_increase_weight_by_image_count', $before);
        }

        $product = Products::where('slug', $vin)->fromApp($app)->fromCompany($company)->firstOrFail();
        $records = array_values(array_filter($indexed, fn (array $record) => $record['id'] === (string) $product->id));

        $this->assertSame(3.0, (float) $product->weight);
        $this->assertCount(2, $records);
        $this->assertSame($photos, collect($records[0]['files'])->pluck('url')->all());
        $this->assertSame(3, $records[0]['weight']);
        $this->assertSame(3, $records[1]['weight']);
    }

    public function testACompanyCanListVehiclesWithoutPhotosOrPrice(): void
    {
        [$channel] = $this->publishVariantsInANewChannel(0);
        $noPhotos = [...$this->vehicle($this->vin()), 'photos' => []];
        $noPrice = [...$this->vehicle($this->vin()), 'publisher_price' => null];
        $company = auth()->user()->getCurrentCompany();
        $settings = [
            ConfigurationEnum::LIST_VEHICLES_WITHOUT_PHOTOS->value,
            ConfigurationEnum::LIST_VEHICLES_WITHOUT_PRICE->value,
        ];

        $byDefault = $this->import($channel, [$noPhotos, $noPrice]);
        array_walk($settings, fn (string $setting) => $company->set($setting, 1));

        try {
            $allowed = $this->import($channel, [$noPhotos, $noPrice]);
        } finally {
            array_walk($settings, fn (string $setting) => $company->del($setting));
        }

        $this->assertSame(0, $byDefault['imported']);
        $this->assertSame(['no photos', 'no publisher price'], array_keys($byDefault['skipped']));
        $this->assertSame(2, $allowed['imported']);
        $this->assertSame([], $allowed['failed']);

        $priceless = Variants::where('sku', $noPrice['vin'])->fromApp(app(Apps::class))->firstOrFail();
        $this->assertSame(1, $this->publishedIn($channel, $priceless));
        $this->assertSame(
            0.0,
            (float) $priceless->variantChannels()->where('channels_id', $channel->getId())->value('price')
        );
        $photoless = Variants::where('sku', $noPhotos['vin'])->fromApp(app(Apps::class))->firstOrFail();
        $this->assertSame(1, $this->publishedIn($channel, $photoless));
        $this->assertSame(0.0, (float) $photoless->product->weight);
    }

    public function testASkippedVehicleIsReportedAndNotImported(): void
    {
        [$channel, [$kept]] = $this->publishVariantsInANewChannel(1);
        $this->resku([$kept], fn () => $this->vin());

        $result = $this->import($channel, [
            $this->vehicle($kept->sku),
            $this->vehicle('M8GDM9AXKP042788B'),
        ]);

        $this->assertSame(1, $result['imported']);
        $this->assertSame(['invalid VIN' => ['M8GDM9AXKP042788B']], $result['skipped']);
    }

    /**
     * @param list<array<string, mixed>> $vehicles
     *
     * @return array<string, mixed>
     */
    private function import(Channels $channel, array $vehicles): array
    {
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $app = app(Apps::class);

        return new ImportPublisherVehiclesAction(
            app: $app,
            company: $company,
            user: $user,
            channel: $channel,
            warehouse: Warehouses::fromApp($app)->fromCompany($company)->firstOrFail(),
            vehicles: collect($vehicles),
        )->execute();
    }

    /**
     * @return array<string, mixed>
     */
    private function vehicle(string $vin): array
    {
        return [
            'vin' => $vin,
            'year' => 2021,
            'make' => 'Toyota',
            'model' => 'Camry',
            'trim' => 'SE',
            'condition' => 2,
            'milleage' => 12000,
            'msrp' => 0,
            'transmission' => 1,
            'exterior_color' => 'Black',
            'description' => '<p>2021 Toyota Camry SE, Black.</p>',
            'publisher_price' => 21500.0,
            'internet_special' => false,
            'photos' => ['https://media.example.test/dealergroups/1/vehicles/1/a.jpg'],
            'equipments' => [],
        ];
    }

    private function publishedProduct(string $slug): Products
    {
        $product = Products::getById((int) $this->createProduct()->json('data.createProduct.id'));
        Products::where('id', $product->getId())->update(['slug' => $slug, 'is_published' => 1]);

        return $product->refresh();
    }

    /**
     * A random VIN with a valid check digit, so the mapper does not skip it.
     */
    private function vin(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPRSTUVWXYZ0123456789';

        $vin = '1';
        for ($i = 1; $i < 17; $i++) {
            $vin .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $vin[8] = Vin::checkDigit($vin);

        return $vin;
    }
}
