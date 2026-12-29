<?php

declare(strict_types=1);

namespace Tests\Inventory\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Kanvas\Activities\Models\Activity;
use Kanvas\Apps\Models\Apps;
use Kanvas\Inventory\Attributes\Actions\CreateAttribute;
use Kanvas\Inventory\Attributes\DataTransferObject\Attributes as AttributesDto;
use Kanvas\Inventory\Attributes\Enums\ConfigEnum;
use Kanvas\Inventory\Attributes\Models\Attributes;
use Kanvas\Inventory\Products\Actions\AddAttributeAction as AddProductAttributeAction;
use Kanvas\Inventory\Products\Actions\CreateProductAction;
use Kanvas\Inventory\Products\Actions\RemoveAttributeAction as RemoveProductAttributeAction;
use Kanvas\Inventory\Products\Actions\UpdateProductAction;
use Kanvas\Inventory\Products\DataTransferObject\Product as ProductDto;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Products\Models\ProductsAttributes;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Variants\Actions\AddAttributeAction as AddVariantAttributeAction;
use Kanvas\Inventory\Variants\Actions\CreateVariantsAction;
use Kanvas\Inventory\Variants\Actions\RemoveAttributeAction as RemoveVariantAttributeAction;
use Kanvas\Inventory\Variants\DataTransferObject\Variants as VariantsDto;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class SensitiveAttributeChangeLogTest extends TestCase
{
    use DatabaseTransactions;

    private Apps $kanvasApp;
    private Users $kanvasUser;
    private Attributes $sensitive;
    private Attributes $regular;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->kanvasUser = auth()->user();

        new InventorySetup($this->kanvasApp, $this->kanvasUser, $this->kanvasUser->getCurrentCompany())->run();

        $this->sensitive = $this->makeAttribute('tag');
        $this->regular = $this->makeAttribute('color');
        $this->markAsSensitive([$this->sensitive->slug]);
    }

    protected function tearDown(): void
    {
        $this->markAsSensitive([]);

        parent::tearDown();
    }

    public function testSensitiveAttributeUpdateLogsOldNewAndCauser(): void
    {
        $product = $this->makeProduct();

        new AddProductAttributeAction($product, $this->sensitive, 'TAG-OLD')->execute();
        new AddProductAttributeAction($product, $this->sensitive, 'TAG-NEW')->execute();
        new AddProductAttributeAction($product, $this->sensitive, 'TAG-NEW')->execute();

        $logs = $this->logsOf($product);

        $this->assertSame(['created', 'updated'], $logs->pluck('event')->all());

        $update = $logs->last();

        $this->assertSame('TAG-OLD', $update->attribute_changes['old']['value']['en']);
        $this->assertSame('TAG-NEW', $update->attribute_changes['attributes']['value']['en']);
        $this->assertSame($this->sensitive->getId(), $update->properties['attribute_id']);
        $this->assertSame($this->sensitive->slug, $update->properties['attribute_slug']);
        $this->assertSame($this->kanvasUser->getId(), (int) $update->causer_id);
        $this->assertNotNull($update->created_at);
    }

    public function testNonSensitiveAttributeLogsNothing(): void
    {
        $product = $this->makeProduct();

        new AddProductAttributeAction($product, $this->regular, 'red')->execute();
        new AddProductAttributeAction($product, $this->regular, 'blue')->execute();
        new RemoveProductAttributeAction($product, $this->regular)->execute();

        $this->assertCount(0, $this->logsOf($product));
    }

    public function testAppWithoutSensitiveAttributesLogsNothing(): void
    {
        $this->markAsSensitive([]);
        $product = $this->makeProduct();

        new AddProductAttributeAction($product, $this->sensitive, 'TAG-OLD')->execute();
        new AddProductAttributeAction($product, $this->sensitive, 'TAG-NEW')->execute();
        new RemoveProductAttributeAction($product, $this->sensitive)->execute();

        $this->assertCount(0, $this->logsOf($product));
    }

    public function testRemovingASensitiveAttributeLogsTheOldValue(): void
    {
        $product = $this->makeProduct();
        new AddProductAttributeAction($product, $this->sensitive, 'TAG-OLD')->execute();

        new RemoveProductAttributeAction($product, $this->sensitive)->execute();

        $this->assertDeletionOf('TAG-OLD', $this->logsOf($product));
    }

    public function testReplacingAllAttributesOnProductUpdateLogsASingleChange(): void
    {
        $product = $this->makeProduct();
        new AddProductAttributeAction($product, $this->sensitive, 'TAG-OLD')->execute();

        new UpdateProductAction(
            $product,
            new ProductDto(
                app: $this->kanvasApp,
                company: $this->kanvasUser->getCurrentCompany(),
                user: $this->kanvasUser,
                name: $product->name,
                attributes: [['name' => $this->sensitive->name, 'value' => 'TAG-NEW']],
            ),
            $this->kanvasUser
        )->execute();

        $logs = $this->logsOf($product);

        $this->assertSame(['created', 'updated'], $logs->pluck('event')->all());
        $this->assertSame('TAG-OLD', $logs->last()->attribute_changes['old']['value']['en']);
        $this->assertSame('TAG-NEW', $logs->last()->attribute_changes['attributes']['value']['en']);
    }

    public function testSavingAndDeletingTheAttributeModelIsLogged(): void
    {
        $product = $this->makeProduct();
        new AddProductAttributeAction($product, $this->sensitive, 'TAG-OLD')->execute();
        $row = ProductsAttributes::where('products_id', $product->getId())
            ->where('attributes_id', $this->sensitive->getId())
            ->firstOrFail();

        $row->setTranslation('value', 'en', 'TAG-NEW');
        $row->save();
        $row->delete();

        $logs = $this->logsOf($product);

        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('event')->all());
        $this->assertSame('TAG-OLD', $logs->get(1)->attribute_changes['old']['value']['en']);
        $this->assertDeletionOf('TAG-NEW', $logs);
    }

    public function testVariantSensitiveAttributeChangesAreLogged(): void
    {
        $product = $this->makeProduct();
        $variant = new CreateVariantsAction(
            new VariantsDto(
                product: $product,
                name: 'AuditVariant-' . uniqid(),
                sku: fake()->unique()->uuid(),
            ),
            $this->kanvasUser
        )->execute();

        new AddVariantAttributeAction($variant, $this->sensitive, 'TAG-OLD')->execute();
        new AddVariantAttributeAction($variant, $this->sensitive, 'TAG-NEW')->execute();
        new RemoveVariantAttributeAction($variant, $this->sensitive)->execute();

        $logs = $this->logsOf($variant);

        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('event')->all());
        $this->assertSame('TAG-OLD', $logs->get(1)->attribute_changes['old']['value']['en']);
        $this->assertDeletionOf('TAG-NEW', $logs);
    }

    private function assertDeletionOf(string $value, Collection $logs): void
    {
        $deletion = $logs->last();

        $this->assertSame('deleted', $deletion->event);
        $this->assertSame($value, $deletion->attribute_changes['old']['value']['en']);
        $this->assertNull($deletion->attribute_changes['attributes']['value']);
    }

    private function logsOf(Products|Variants $subject): Collection
    {
        return Activity::query()
            ->where('log_name', 'sensitive-attribute-' . $subject->companies_id . '-' . $subject->apps_id)
            ->where('subject_type', $subject::class)
            ->where('subject_id', $subject->getId())
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    private function markAsSensitive(array $slugs): void
    {
        $this->kanvasApp->set(ConfigEnum::SENSITIVE_ATTRIBUTE_SLUGS->value, $slugs);
    }

    private function makeProduct(): Products
    {
        return new CreateProductAction(
            new ProductDto(
                app: $this->kanvasApp,
                company: $this->kanvasUser->getCurrentCompany(),
                user: $this->kanvasUser,
                name: 'AuditProduct-' . uniqid(),
            ),
            $this->kanvasUser
        )->execute();
    }

    private function makeAttribute(string $prefix): Attributes
    {
        $name = $prefix . '-' . uniqid();

        return new CreateAttribute(
            new AttributesDto(
                company: $this->kanvasUser->getCurrentCompany(),
                app: $this->kanvasApp,
                user: $this->kanvasUser,
                name: $name,
                slug: $name,
                attributeType: null,
                isVisible: true,
            ),
            $this->kanvasUser
        )->execute();
    }
}
