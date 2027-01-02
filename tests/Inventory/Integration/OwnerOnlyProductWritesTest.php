<?php

declare(strict_types=1);

namespace Tests\Inventory\Integration;

use Illuminate\Auth\Access\AuthorizationException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Inventory\Products\Actions\CreateProductAction;
use Kanvas\Inventory\Products\DataTransferObject\Product;
use Kanvas\Inventory\Products\Enums\ConfigurationEnum;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Products\Repositories\ProductsRepository;
use Kanvas\Inventory\Support\Setup;
use Kanvas\Inventory\Variants\Actions\CreateVariantsAction;
use Kanvas\Inventory\Variants\DataTransferObject\Variants as VariantsDto;
use Kanvas\Inventory\Variants\Repositories\VariantsRepository;
use Kanvas\Inventory\Variants\Services\VariantService;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class OwnerOnlyProductWritesTest extends TestCase
{
    private Apps $kanvasApp;
    private Companies $company;
    private Users $owner;
    private Users $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->owner = Users::factory()->create();
        $this->stranger = Users::factory()->create();
        $this->company = Companies::factory()->create(['users_id' => $this->owner->getId()]);
        $this->company->associateApp($this->kanvasApp);
        $this->company->associateUserApp($this->owner, $this->kanvasApp, 1);
        $this->company->associateUserApp($this->stranger, $this->kanvasApp, 1);
        $this->company->associateUser($this->stranger, true, $this->company->defaultBranch);

        new Setup($this->kanvasApp, $this->owner, $this->company)->run();
    }

    public function testASlugTakenByAnotherUserGetsTheCallerAProductOfTheirOwnInAnOwnerOnlyCompany(): void
    {
        $this->company->set(ConfigurationEnum::OWNER_ONLY_WRITES->value, 1);
        $name = 'Kia Picanto ' . uniqid();
        $sku = 'Kia_2023_' . uniqid();
        $original = $this->createProduct($this->owner, $name, $sku, uniqueSku: false);
        $originalVariant = $original->variants()->first();

        $own = $this->createProduct($this->stranger, $name, $sku, uniqueSku: false);
        $retried = $this->createProduct($this->stranger, $name, $sku, uniqueSku: false);

        $this->assertNotSame($original->getId(), $own->getId());
        $this->assertSame($own->getId(), $retried->getId());
        $this->assertSame($original->slug . '-' . $this->stranger->getId(), $own->slug);
        $this->assertSame($this->stranger->getId(), (int) $own->users_id);
        $this->assertSame($sku . '-' . $this->stranger->getId(), $own->variants()->first()->sku);
        $this->assertSame($this->owner->getId(), (int) $original->refresh()->users_id);
        $this->assertSame($name, $original->name);
        $this->assertSame($sku, $originalVariant->refresh()->sku);
        $this->assertSame($original->getId(), (int) $originalVariant->products_id);
        $this->assertSame(1, Products::where('slug', $original->slug)->fromCompany($this->company)->count());
    }

    public function testWithoutTheFlagASlugMatchStillReusesTheProduct(): void
    {
        $name = 'Kia Picanto ' . uniqid();
        $original = $this->createProduct($this->owner, $name, 'TAG-OWNER');

        $reused = $this->createProduct($this->stranger, $name, 'TAG-STRANGER');

        $this->assertSame($original->getId(), $reused->getId());
    }

    public function testOnlyTheOwnerOrAnAdminGetsAProductForWriteInAnOwnerOnlyCompany(): void
    {
        $this->company->set(ConfigurationEnum::OWNER_ONLY_WRITES->value, 1);
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');

        $this->assertSame(
            $product->getId(),
            ProductsRepository::getByIdForWrite($product->getId(), $this->company, $this->owner)->getId()
        );
        $this->assertTrue($product->isWritableBy(auth()->user()));
        $this->assertFalse($product->isWritableBy($this->stranger));

        $this->expectException(AuthorizationException::class);
        ProductsRepository::getByIdForWrite($product->getId(), $this->company, $this->stranger);
    }

    public function testAnotherUserCannotWriteAVariantOfAProductTheyDoNotOwnInAnOwnerOnlyCompany(): void
    {
        $this->company->set(ConfigurationEnum::OWNER_ONLY_WRITES->value, 1);
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');
        $variant = $product->variants()->first();

        $this->assertSame(
            $variant->getId(),
            VariantsRepository::getByIdForWrite($variant->getId(), $this->company, $this->owner)->getId()
        );

        $this->expectException(AuthorizationException::class);
        VariantsRepository::getByIdForWrite($variant->getId(), $this->company, $this->stranger);
    }

    public function testAnotherUserCannotAddAVariantToAProductTheyDoNotOwnInAnOwnerOnlyCompany(): void
    {
        $this->company->set(ConfigurationEnum::OWNER_ONLY_WRITES->value, 1);
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');

        $this->expectException(AuthorizationException::class);

        new CreateVariantsAction(
            VariantsDto::from([
                'product' => $product,
                'products_id' => $product->getId(),
                'name' => 'Stranger variant',
                'sku' => 'STRANGER-' . uniqid(),
            ]),
            $this->stranger,
        )->execute();
    }

    public function testAnotherUserCannotUpdateAVariantOfAProductTheyDoNotOwnThroughTheirOwnProductBySku(): void
    {
        $this->company->set(ConfigurationEnum::OWNER_ONLY_WRITES->value, 1);
        $ownerProduct = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');
        $strangerProduct = $this->createProduct($this->stranger, 'Kia Sportage ' . uniqid(), 'TAG-STRANGER');
        $ownerVariant = $ownerProduct->variants()->first();

        $this->expectException(AuthorizationException::class);

        try {
            VariantService::createVariantsFromArray(
                $strangerProduct,
                [['name' => 'Taken over', 'sku' => $ownerVariant->sku]],
                $this->stranger,
            );
        } finally {
            $this->assertSame($ownerProduct->getId(), (int) $ownerVariant->refresh()->products_id);
            $this->assertNotSame('Taken over', $ownerVariant->name);
        }
    }

    public function testAnAdminReusingAProductKeepsItsOwner(): void
    {
        $this->company->set(ConfigurationEnum::OWNER_ONLY_WRITES->value, 1);
        $name = 'Kia Picanto ' . uniqid();
        $original = $this->createProduct($this->owner, $name, 'TAG-OWNER');

        $this->createProduct(auth()->user(), $name, 'TAG-ADMIN');

        $this->assertSame($this->owner->getId(), (int) $original->refresh()->users_id);
    }

    public function testAnAdminImportingAnExistingVariantKeepsItsOwner(): void
    {
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');
        $variant = $product->variants()->first();

        VariantService::createVariantsFromArray(
            $product,
            [['name' => 'Renamed by the admin', 'sku' => $variant->sku]],
            auth()->user(),
        );

        $variant->refresh();
        $this->assertSame('Renamed by the admin', $variant->name);
        $this->assertSame($this->owner->getId(), (int) $variant->users_id);
    }

    public function testAnAdminCreatingAVariantThatAlreadyExistsKeepsItsOwner(): void
    {
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');
        $variant = $product->variants()->first();

        $saved = new CreateVariantsAction(
            VariantsDto::from([
                'product' => $product,
                'products_id' => $product->getId(),
                'name' => 'Renamed by the admin',
                'sku' => $variant->sku,
            ]),
            auth()->user(),
        )->execute();

        $this->assertSame($variant->getId(), $saved->getId());
        $this->assertSame($this->owner->getId(), (int) $saved->refresh()->users_id);
    }

    public function testAVariantWrittenByAnotherCompanyUserMovesToThem(): void
    {
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');
        $variant = $product->variants()->first();

        VariantService::createVariantsFromArray(
            $product,
            [['name' => 'Renamed by the stranger', 'sku' => $variant->sku]],
            $this->stranger,
        );

        $this->assertSame($this->stranger->getId(), (int) $variant->refresh()->users_id);
    }

    public function testANewVariantBelongsToWhoCreatesIt(): void
    {
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');

        $variant = new CreateVariantsAction(
            VariantsDto::from([
                'product' => $product,
                'products_id' => $product->getId(),
                'name' => 'Added by the admin',
                'sku' => 'ADMIN-' . uniqid(),
            ]),
            auth()->user(),
        )->execute();

        $this->assertSame(auth()->user()->getId(), (int) $variant->users_id);
    }

    public function testWithoutTheFlagAnyCompanyUserCanWrite(): void
    {
        $product = $this->createProduct($this->owner, 'Kia Picanto ' . uniqid(), 'TAG-OWNER');

        $this->assertTrue($product->isWritableBy($this->stranger));
    }

    private function createProduct(
        Users $user,
        string $name,
        string $sku,
        bool $uniqueSku = true
    ): Products {
        return new CreateProductAction(
            new Product(
                app: $this->kanvasApp,
                company: $this->company,
                user: $user,
                name: $name,
                sku: $uniqueSku ? $sku . '-' . uniqid() : $sku,
                warehouses: [[
                    'quantity' => 1,
                    'price' => 0.1,
                ]],
            ),
            $user,
        )->execute();
    }
}
