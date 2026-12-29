<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Products\Actions;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Facades\DB;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Inventory\Categories\Repositories\CategoriesRepository;
use Kanvas\Inventory\Products\DataTransferObject\Product as ProductDto;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Recommendations\Enrichment\Jobs\EnrichProductJob;
use Kanvas\Souk\Taxes\Models\TaxCategory;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class UpdateProductAction
{
    protected bool $runWorkflow = true;

    public function __construct(
        protected Products $product,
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

        // Disabling BEFORE the update (not just guarding the explicit fire below) so
        // ProductsObserver::saved() — which fires on this same $this->product instance as part of
        // the update() call — also honors runWorkflow, instead of only the explicit call at the end.
        if (! $this->runWorkflow) {
            $this->product->disableWorkflows();
        }

        try {
            DB::connection('inventory')->beginTransaction();

            $this->product->update(
                [
                    'products_types_id' => $this->productDto->productsType?->getId() ?? $this->product->products_types_id,
                    'name' => $this->productDto->name,
                    'slug' => $this->productDto->slug ?? $this->product->slug,
                    'description' => $this->productDto->getDescription() ?? $this->product->description,
                    'short_description' => $this->productDto->short_description ?? $this->product->short_description,
                    'html_description' => ! empty($this->productDto->html_description)
                    ? $this->productDto->html_description
                    : (! empty($this->product->html_description)
                        ? $this->product->html_description
                        : (! empty($this->productDto->getDescription())
                            ? $this->productDto->getDescription()
                            : $this->product->description)),
                    'warranty_terms' => $this->productDto->warranty_terms ?? $this->product->warranty_terms,
                    'upc' => $this->productDto->upc ?? $this->product->upc,
                    'status_id' => $this->productDto->status_id ?? $this->product->status_id,
                    'weight' => $this->productDto->weight ?? $this->product->weight ?? 0,
                    'tax_category' => $this->productDto->tax_category ?? $this->product->tax_category,
                    'tax_code_override' => $this->productDto->tax_code_override ?? $this->product->tax_code_override,
                ]
            );

            if (! empty($this->productDto->files)) {
                $this->product->addMultipleFilesFromUrl($this->productDto->files);
            }

            if (! empty($this->productDto->categories)) {
                $this->product->productsCategories()->forceDelete();

                foreach ($this->productDto->categories as $category) {
                    (new AddCategoryAction(
                        $this->product,
                        CategoriesRepository::getById((int) $category['id'], $this->product->company)
                    ))->execute();
                }
            }

            if ($this->productDto->attributes || empty($this->productDto->attributes)) {
                $this->product->recordSensitiveAttributeChanges(function (): void {
                    $this->product->attributeValues()->forceDelete();
                    $this->product->addAttributes($this->user, $this->productDto->attributes);
                });
            }

            DB::connection('inventory')->commit();
        } catch (Throwable $e) {
            DB::connection('inventory')->rollback();

            throw $e;
        }

        if ($this->product->shouldBeSearchable()) {
            $this->product->searchable();
        } else {
            $this->product->unsearchable();
        }

        // No `if ($this->runWorkflow)` guard here — disableWorkflows() above already makes this
        // (and anything else on $this->product) a no-op when the caller asked to suppress workflows.
        $this->product->fireWorkflow(
            WorkflowEnum::UPDATED->value,
            true
        );

        EnrichProductJob::dispatchIfEnabled($this->product);

        return $this->product;
    }
}
