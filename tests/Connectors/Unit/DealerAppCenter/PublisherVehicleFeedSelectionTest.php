<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\DealerAppCenter;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Kanvas\Connectors\DealerAppCenter\Services\PublisherVehicleFeedService;
use PDO;
use Tests\TestCaseUnit;

final class PublisherVehicleFeedSelectionTest extends TestCaseUnit
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $schema = $this->db->getSchemaBuilder();

        $schema->create('vehicles', function (Blueprint $table) {
            $table->integer('id');
            $table->integer('rooftop_id')->default(1);
            $table->string('stock_number');
            $table->integer('condition');
            $table->integer('year');
            $table->integer('milleage');
            $table->integer('is_deleted')->default(0);
            $table->integer('archived')->default(0);
        });
        $schema->create('rooftops', function (Blueprint $table) {
            $table->integer('id');
            $table->string('address')->nullable();
            $table->string('address2')->nullable();
            $table->string('city')->nullable();
            $table->string('zip')->nullable();
            $table->string('phone')->nullable();
        });
        $schema->create('vehicles_publisher_history', function (Blueprint $table) {
            $table->integer('vehicles_id');
            $table->integer('publishers_id');
            $table->integer('active')->default(1);
            $table->integer('is_deleted')->default(0);
        });
        $schema->create('vehicles_prices', function (Blueprint $table) {
            $table->integer('vehicles_id');
            $table->integer('prices_id')->default(1);
            $table->integer('prices_types_id')->default(1);
            $table->integer('value');
            $table->integer('is_active')->default(1);
        });
        $schema->create('vehicle_media', function (Blueprint $table) {
            $table->integer('vehicles_id');
            $table->integer('is_stock');
            $table->integer('retake')->default(0);
            $table->integer('is_deleted')->default(0);
        });

        $this->vehicle(1, 'NEW-ON-FEED', condition: 1, year: 2024, mileage: 5, onPublisher: true);
        $this->vehicle(2, 'NEW-TOO-OLD', condition: 1, year: 2020, mileage: 5);
        $this->vehicle(3, 'USED-LOW-MILES', condition: 2, year: 2022, mileage: 50, onPublisher: true);
        $this->vehicle(4, 'STOCK-PHOTO-ONLY', condition: 1, year: 2024, mileage: 5, realPhoto: false);
        $this->vehicle(5, 'NO-PRICE', condition: 1, year: 2024, mileage: 5, price: 0);
        $this->vehicle(6, 'ARCHIVED', condition: 1, year: 2024, mileage: 5, archived: true);
        $this->vehicle(7, 'RETAKE-PHOTO-ONLY', condition: 1, year: 2024, mileage: 5, retakePhoto: true);
    }

    public function testThePublisherFeedKeepsOnlyWhatThePublisherSyndicatesUnderItsRules(): void
    {
        $this->assertSame(['NEW-ON-FEED'], $this->selected(allInventory: false));
    }

    public function testAllInventoryKeepsEveryActiveVehicleWithAPriceAndARealPhoto(): void
    {
        $this->assertSame(['NEW-ON-FEED', 'NEW-TOO-OLD', 'USED-LOW-MILES'], $this->selected(allInventory: true));
    }

    public function testARooftopCanListVehiclesWithoutARealPhotoOrWithoutAPrice(): void
    {
        $always = ['NEW-ON-FEED', 'NEW-TOO-OLD', 'USED-LOW-MILES'];

        $this->assertSame(
            [...$always, 'STOCK-PHOTO-ONLY', 'RETAKE-PHOTO-ONLY'],
            $this->selected(allInventory: true, withoutPhotos: [1])
        );
        $this->assertSame([...$always, 'NO-PRICE'], $this->selected(allInventory: true, withoutPrice: [1]));
        $this->assertSame(
            $always,
            $this->selected(
                allInventory: true,
                withoutPhotos: [2],
                withoutPrice: [2]
            )
        );
    }

    /**
     * @param list<int> $withoutPhotos rooftop ids
     * @param list<int> $withoutPrice rooftop ids
     *
     * @return list<string>
     */
    private function selected(bool $allInventory, array $withoutPhotos = [], array $withoutPrice = []): array
    {
        $service = new class (
            db: $this->db,
            mediaUrl: 'https://media.example.test',
            allInventory: $allInventory,
            withoutPhotosRooftopIds: $withoutPhotos,
            withoutPriceRooftopIds: $withoutPrice,
        ) extends PublisherVehicleFeedService {
            public function stockNumbers(): array
            {
                return $this->eligibleVehiclesQuery()->orderBy('v.id')->pluck('v.stock_number')->all();
            }
        };

        return $service->stockNumbers();
    }

    private function vehicle(
        int $id,
        string $stockNumber,
        int $condition,
        int $year,
        int $mileage,
        bool $onPublisher = false,
        bool $realPhoto = true,
        bool $retakePhoto = false,
        int $price = 25000,
        bool $archived = false,
    ): void {
        $this->db->table('vehicles')->insert([
            'id' => $id,
            'stock_number' => $stockNumber,
            'condition' => $condition,
            'year' => $year,
            'milleage' => $mileage,
            'archived' => (int) $archived,
        ]);
        $this->db->table('vehicles_prices')->insert(['vehicles_id' => $id, 'value' => $price]);
        $this->db->table('vehicle_media')->insert([
            'vehicles_id' => $id,
            'is_stock' => (int) ! $realPhoto,
            'retake' => (int) $retakePhoto,
        ]);

        if ($onPublisher) {
            $this->db->table('vehicles_publisher_history')->insert([
                'vehicles_id' => $id,
                'publishers_id' => PublisherVehicleFeedService::DEFAULT_PUBLISHER_ID,
            ]);
        }
    }
}
