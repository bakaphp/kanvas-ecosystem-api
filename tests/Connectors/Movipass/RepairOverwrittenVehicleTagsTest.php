<?php

declare(strict_types=1);

namespace Tests\Connectors\Movipass;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Movipass\Actions\Corrections\FindOverwrittenVehiclesAction;
use Kanvas\Connectors\Movipass\Enums\OverwrittenVehicleVerdictEnum;
use Kanvas\Connectors\Movipass\Support\OverwrittenVehicle;
use Kanvas\Inventory\Products\Actions\CreateProductAction;
use Kanvas\Inventory\Products\DataTransferObject\Product;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\Support\Setup;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class RepairOverwrittenVehicleTagsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    private Apps $kanvasApp;
    private Companies $company;
    private Users $owner;
    private Users $writer;
    private ProductsTypes $vehicleType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->owner = Users::factory()->create();
        $this->writer = Users::factory()->create();
        $this->company = Companies::factory()->create(['users_id' => $this->owner->getId()]);
        $this->company->associateApp($this->kanvasApp);
        $this->company->associateUserApp($this->owner, $this->kanvasApp, 1);
        $this->company->associateUserApp($this->writer, $this->kanvasApp, 1);
        $this->company->associateUser($this->writer, true, $this->company->defaultBranch);

        new Setup($this->kanvasApp, $this->owner, $this->company)->run();

        $this->vehicleType = ProductsTypes::firstOrCreate(
            ['slug' => 'vehicle', 'apps_id' => $this->kanvasApp->getId(), 'companies_id' => $this->company->getId()],
            ['name' => 'vehicle', 'users_id' => $this->owner->getId(), 'weight' => 0]
        );
    }

    public function testAVehicleWhoseTagDiffersFromTheOwnersOrdersIsWrongAndCountsTheRechargesToTheOtherTag(): void
    {
        $vehicle = $this->vehicle('Toyota_2019_' . uniqid() . '_', '611931');
        $this->order($vehicle, '611931', Carbon::now()->subDay(), 500);
        $this->overwrite($vehicle, '02060203');
        $this->order($vehicle, '02060203', Carbon::now()->addDays(3), 1000);
        $this->order($vehicle, '02060203', Carbon::now()->addDays(4), 700, 'failed');

        $found = $this->find($vehicle);

        $this->assertSame(OverwrittenVehicleVerdictEnum::WRONG, $found->verdict());
        $this->assertTrue($found->rechargedOtherTag());
        $this->assertSame('611931', $found->ownerTag);
        $this->assertSame('02060203', $found->currentTag);
        $this->assertSame(1, $found->ownerPaidRechargesWithOtherTag);
        $this->assertEqualsWithDelta(1000.0, $found->ownerPaidAmountWithOtherTag, 0.001);
    }

    public function testAVehicleThatKeptTheOwnersTagIsOk(): void
    {
        $vehicle = $this->vehicle('Toyota_2007_' . uniqid() . '_', '01065699');
        $this->order($vehicle, '01065699', Carbon::now()->subDay(), 300);
        $this->overwrite($vehicle, '01065699');

        $this->assertSame(OverwrittenVehicleVerdictEnum::OK, $this->find($vehicle)->verdict());
    }

    public function testWithoutOrdersAPlatelessSlugIsWrongAndASlugWithAPlateIsOk(): void
    {
        $plateless = $this->vehicle('Kia_2021_' . uniqid() . '_', '1079401');
        $withPlate = $this->vehicle('Kia_2021_' . uniqid() . '_A035434', '1079402');
        $this->overwrite($plateless, '9999991');
        $this->overwrite($withPlate, '9999992');

        $this->assertSame(OverwrittenVehicleVerdictEnum::WRONG, $this->find($plateless)->verdict());
        $this->assertFalse($this->find($plateless)->rechargedOtherTag());
        $this->assertSame(OverwrittenVehicleVerdictEnum::OK, $this->find($withPlate)->verdict());
    }

    public function testAVariantChangedRightAfterItWasCreatedIsNotAnOverwrite(): void
    {
        $vehicle = $this->vehicle('Ford_2014_' . uniqid() . '_', '00405000');
        DB::connection('inventory')->table('products_variants')
            ->where('products_id', $vehicle->getId())
            ->update(['users_id' => $this->writer->getId()]);

        $found = new FindOverwrittenVehiclesAction($this->kanvasApp, $this->company)->execute()
            ->first(fn (OverwrittenVehicle $v): bool => $v->productId === $vehicle->getId());

        $this->assertNull($found);
    }

    public function testDryRunWritesNothingAndApplyClearsTheTagAndItsBalanceDataOfTheWrongOnes(): void
    {
        $known = $this->vehicle('Toyota_2019_' . uniqid() . '_', '611931');
        $this->order($known, '611931', Carbon::now()->subDay(), 500);
        $this->overwrite($known, '02060203');
        $known->addAttribute('tag_balance', '400');
        $unknown = $this->vehicle('Kia_2021_' . uniqid() . '_', '1079401');
        $this->overwrite($unknown, '9999991');
        $ok = $this->vehicle('Toyota_2007_' . uniqid() . '_', '01065699');
        $this->order($ok, '01065699', Carbon::now()->subDay(), 300);
        $this->overwrite($ok, '01065699');

        $arguments = ['app_id' => $this->kanvasApp->getId(), 'company_id' => $this->company->getId()];

        $this->artisan('kanvas-movipass:repair-overwritten-vehicle-tags', $arguments)->assertSuccessful();

        $this->assertSame('02060203', $this->tagOf($known));
        $this->assertSame('400', $this->attributeOf($known, 'tag-balance'));

        $this->artisan('kanvas-movipass:repair-overwritten-vehicle-tags', [...$arguments, '--apply' => true])
            ->assertSuccessful();

        $this->assertNull($this->tagOf($known));
        $this->assertNull($this->attributeOf($known, 'tag-balance'));
        $this->assertNull($this->tagOf($unknown));
        $this->assertSame('01065699', $this->tagOf($ok));
        $this->assertNull($this->findOrNull($known));
        $this->assertNull($this->findOrNull($unknown));
        $this->assertSame($this->owner->getId(), (int) $known->variants()->first()->users_id);

        $unknown->refresh()->addAttribute('tag_number', '00001079401');

        $this->assertSame('00001079401', $this->tagOf($unknown));
    }

    public function testARealSlugCollisionIsFoundAndTheOwnerKeepsTheProduct(): void
    {
        $slug = 'Kia_2023_' . uniqid() . '_';
        $vehicle = $this->vehicle($slug, '01282032');
        $this->order($vehicle, '01282032', Carbon::now()->subDays(2), 500);
        DB::connection('inventory')->table('products_variants')
            ->where('products_id', $vehicle->getId())
            ->update(['created_at' => Carbon::now()->subDays(3)]);

        $this->actingAs($this->writer);
        $collided = $this->vehicle($slug, '1012303', $this->writer);

        $found = $this->find($vehicle);

        $this->assertSame($vehicle->getId(), $collided->getId());
        $this->assertSame($this->owner->getId(), $found->ownerId);
        $this->assertSame($this->writer->getId(), $found->writerId);
        $this->assertSame('1012303', $found->currentTag);
        $this->assertSame('01282032', $found->ownerTag);
        $this->assertSame(OverwrittenVehicleVerdictEnum::WRONG, $found->verdict());
    }

    public function testASecondApplyLeavesARepairedVehicleAlone(): void
    {
        $vehicle = $this->vehicle('Kia_2021_' . uniqid() . '_', '1079401');
        $this->overwrite($vehicle, '9999991');
        $arguments = [
            'app_id' => $this->kanvasApp->getId(),
            'company_id' => $this->company->getId(),
            '--apply' => true,
        ];

        $this->artisan('kanvas-movipass:repair-overwritten-vehicle-tags', $arguments)->assertSuccessful();
        $vehicle->refresh()->addAttribute('tag_number', '00001079401');
        $this->artisan('kanvas-movipass:repair-overwritten-vehicle-tags', $arguments)->assertSuccessful();

        $this->assertNull($this->findOrNull($vehicle));
        $this->assertSame($this->owner->getId(), (int) $vehicle->variants()->first()->users_id);
        $this->assertSame('00001079401', $this->tagOf($vehicle));
    }

    private function vehicle(string $slug, string $tag, ?Users $user = null): Products
    {
        $user ??= $this->owner;

        return new CreateProductAction(
            new Product(
                app: $this->kanvasApp,
                company: $this->company,
                user: $user,
                name: 'Vehicle ' . uniqid(),
                productsType: $this->vehicleType,
                sku: $slug,
                attributes: [['name' => 'tag_number', 'value' => $tag]],
                slug: $slug,
            ),
            $user,
        )->setRunWorkflow(false)->execute();
    }

    private function overwrite(Products $vehicle, string $tag): void
    {
        $vehicle->addAttribute('tag_number', $tag);

        DB::connection('inventory')->table('products_variants')
            ->where('products_id', $vehicle->getId())
            ->update(['users_id' => $this->writer->getId(), 'updated_at' => Carbon::now()->addDay()]);
    }

    private function order(
        Products $vehicle,
        string $tag,
        Carbon $at,
        float $amount,
        string $paymentStatus = PaymentStatusEnum::PAID->value
    ): void {
        $order = Order::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->owner->getId())
            ->create([
                'metadata' => ['data' => ['paso_rapido_tag' => $tag]],
                'total_gross_amount' => $amount,
                'payment_status' => $paymentStatus,
                'created_at' => $at,
            ]);

        $item = new OrderItem();
        $item->apps_id = $this->kanvasApp->getId();
        $item->order_id = $order->id;
        $item->variant_id = $vehicle->variants()->first()->getId();
        $item->variant_name = $vehicle->name;
        $item->product_name = $vehicle->name;
        $item->product_sku = 'tag-recharge';
        $item->quantity = 1;
        $item->unit_price_net_amount = $amount;
        $item->unit_price_gross_amount = $amount;
        $item->quantity_fulfilled = 0;
        $item->currency = 'DOP';
        $item->is_public = 1;
        $item->save();
    }

    private function find(Products $vehicle): OverwrittenVehicle
    {
        return $this->findOrNull($vehicle);
    }

    private function findOrNull(Products $vehicle): ?OverwrittenVehicle
    {
        return new FindOverwrittenVehiclesAction($this->kanvasApp, $this->company)->execute()
            ->first(fn (OverwrittenVehicle $v): bool => $v->productId === $vehicle->getId());
    }

    private function tagOf(Products $vehicle): ?string
    {
        return $this->attributeOf($vehicle, 'tag-number');
    }

    private function attributeOf(Products $vehicle, string $slug): ?string
    {
        $value = DB::connection('inventory')->table('products_attributes as pa')
            ->join('attributes as a', 'a.id', '=', 'pa.attributes_id')
            ->where('pa.products_id', $vehicle->getId())
            ->where('pa.is_deleted', 0)
            ->where('a.slug', $slug)
            ->value('pa.value');

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? ($decoded['en'] ?? null) : $value;
    }
}
