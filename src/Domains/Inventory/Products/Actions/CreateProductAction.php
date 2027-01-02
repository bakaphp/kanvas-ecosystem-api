<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Products\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Inventory\Categories\Repositories\CategoriesRepository;
use Kanvas\Inventory\Products\DataTransferObject\Product as ProductDto;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Recommendations\Enrichment\Jobs\EnrichProductJob;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Services\VariantService;
use Kanvas\Souk\Taxes\Models\TaxCategory;
use Kanvas\Workflow\Enums\WorkflowEnum;

class CreateProductAction
{
    protected Apps $app;
    protected bool $runWorkflow = true;

    public function __construct(
        protected ProductDto $productDto,
        protected UserInterface $user,
    ) {
    }

    public function execute(): Products
    {
        CompaniesRepository::userAssociatedToCompany(
            $this->productDto->company,
            $this->user
        );

        TaxCategory::assertCodesExist($this->productDto->app, $this->productDto->tax_category);

        $products = DB::connection('inventory')->transaction(function () {
            $productType = $this->productDto?->productsType?->getId();

            $search = [
                'slug' => $this->productDto->slug ?? Str::slug($this->productDto->name),
                'apps_id' => $this->productDto->app->getId(),
                'companies_id' => $this->productDto->company->getId(),
            ];

            // Add a lock to prevent race conditions
            // First check if the product exists and lock the row if it does
            $existingProduct = Products::where($search)->lockForUpdate()->first();

            if ($existingProduct !== null && ! $existingProduct->isWritableBy($this->user)) {
                $this->claimOwnIdentity($search['slug']);
                $search['slug'] = $this->productDto->slug;
                $existingProduct = Products::where($search)->lockForUpdate()->first();

                if ($existingProduct !== null && ! $existingProduct->isWritableBy($this->user)) {
                    throw new AuthorizationException('A product with this slug already belongs to another user');
                }
            }

            $description = $this->productDto->getDescription();
            if (blank($description)) {
                $description = $existingProduct?->description ?? $description;
            }
            $htmlDescription = $this->productDto->html_description;
            if (empty($htmlDescription)) {
                $htmlDescription = $existingProduct !== null && $existingProduct->description === $description
                    ? $existingProduct->html_description ?? $description
                    : $description;
            }

            $updateData = [
                'products_types_id' => $productType,
                'name' => $this->productDto->name,
                'description' => $description,
                'short_description' => $this->productDto->short_description ?? $existingProduct?->short_description,
                'html_description' => $htmlDescription,
                'warranty_terms' => $this->productDto->warranty_terms ?? $existingProduct?->warranty_terms,
                'upc' => $this->productDto->upc ?? $existingProduct?->upc,
                'status_id' => $this->productDto->status_id ?? $existingProduct?->status_id,
                'users_id' => $this->user->getId(),
                'weight' => $this->productDto->weight ?? $existingProduct?->weight ?? 0,
                'tax_category' => $this->productDto->tax_category ?? $existingProduct?->tax_category,
                'tax_code_override' => $this->productDto->tax_code_override ?? $existingProduct?->tax_code_override,
            ];

            //for now use isAdmin until we have the full role online
            if ($this->user->can('is_published', Products::class) || $this->user->isAdmin()) {
                $updateData['is_published'] = $this->productDto->is_published;
                $updateData['published_at'] = Carbon::now();
            }

            if ($productType == null) {
                unset($updateData['products_types_id']);
            }

            // Use the existing product if found, otherwise create a new one
            if ($existingProduct) {
                $existingProduct->update($updateData);
                $products = $existingProduct;
            } else {
                $products = Products::create(array_merge($search, $updateData));
            }

            if (! empty($this->productDto->files)) {
                $products->addMultipleFilesFromUrl($this->productDto->files);
            }

            if ($this->productDto->categories) {
                foreach ($this->productDto->categories as $category) {
                    $category = CategoriesRepository::getById((int) $category['id'], $this->productDto->company);
                    (new AddCategoryAction(
                        $products,
                        $category
                    ))->execute();
                }
            }

            if ($this->productDto->attributes) {
                $products->addAttributes($this->productDto->user, $this->productDto->attributes);
            }

            if ($this->productDto->variants) {
                VariantService::createVariantsFromArray(
                    $products,
                    $this->productDto->variants,
                    $this->user,
                    $this->runWorkflow
                );
            } else {
                VariantService::createDefaultVariant($products, $this->user, $this->productDto);
            }

            return $products;
        }, 3);

        if ($products->shouldBeSearchable()) {
            $products->searchable();
        } else {
            $products->unsearchable();
        }

        if ($this->runWorkflow) {
            $products->fireWorkflow(
                WorkflowEnum::CREATED->value,
                true
            );
        }

        EnrichProductJob::dispatchIfEnabled($products);

        return $products;
    }

    private function claimOwnIdentity(string $takenSlug): void
    {
        $suffix = '-' . $this->user->getId();

        $this->productDto->slug = $takenSlug . $suffix;
        $this->productDto->sku = $this->ownSku($this->productDto->sku ?? Str::slug($this->productDto->name), $suffix);
        $this->productDto->variants = array_map(
            fn (array $variant): array => isset($variant['sku'])
                ? ['sku' => $this->ownSku((string) $variant['sku'], $suffix)] + $variant
                : $variant,
            $this->productDto->variants
        );
    }

    private function ownSku(string $sku, string $suffix): string
    {
        $taken = Variants::where('sku', $sku)
            ->fromCompany($this->productDto->company)
            ->fromApp($this->productDto->app)
            ->notDeleted()
            ->first();

        return $taken !== null && ! $taken->product->isWritableBy($this->user) ? $sku . $suffix : $sku;
    }

    public function setRunWorkflow(bool $runWorkflow): self
    {
        $this->runWorkflow = $runWorkflow;

        return $this;
    }
}
