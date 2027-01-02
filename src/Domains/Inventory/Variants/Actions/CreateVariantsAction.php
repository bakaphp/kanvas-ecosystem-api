<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Variants\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\DataTransferObject\Variants as VariantsDto;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Validations\UniqueSkuRule;
use Kanvas\Souk\Taxes\Models\TaxCategory;
use Kanvas\Workflow\Enums\WorkflowEnum;

class CreateVariantsAction
{
    protected bool $runWorkflow = true;

    /**
     * __construct.
     */
    public function __construct(
        protected VariantsDto $variantDto,
        protected UserInterface $user
    ) {
    }

    public function disableWorkflow(): static
    {
        $this->runWorkflow = false;

        return $this;
    }

    /**
     * execute.
     */
    public function execute(): Variants
    {
        CompaniesRepository::userAssociatedToCompany(
            $this->variantDto->product->company,
            $this->user
        );

        if (! $this->variantDto->product->isWritableBy($this->user)) {
            throw new AuthorizationException('You are not allowed to modify this product');
        }

        TaxCategory::assertCodesExist($this->variantDto->product->app, $this->variantDto->tax_category);

        $search = [
            'products_id' => $this->variantDto->product->getId(),
            'sku' => $this->variantDto->sku,
            'companies_id' => $this->variantDto->product->companies_id,
            'apps_id' => $this->variantDto->product->apps_id,
        ];

        $existingVariant = Variants::where($search)->first();

        $validator = Validator::make(
            ['sku' => $this->variantDto->sku],
            ['sku' => new UniqueSkuRule($this->variantDto->product->app, $this->variantDto->product->company, $existingVariant)]
        );

        if ($validator->fails()) {
            throw new ValidationException($validator->messages()->__toString());
        }

        $variant = Variants::updateOrCreate(
            $search,
            [
                'name' => $this->variantDto->name,
                'users_id' => $existingVariant !== null && $this->user->isAdmin()
                    ? $existingVariant->users_id
                    : $this->user->getId(),
                'slug' => $this->variantDto->slug ?? Str::slug($this->variantDto->name),
                'description' => $this->variantDto->getDescription(),
                'short_description' => $this->variantDto->short_description,
                'html_description' => ! empty($this->variantDto->html_description) ? $this->variantDto->html_description : $this->variantDto->getDescription(),
                'status_id' => $this->variantDto->status_id,
                'ean' => $this->variantDto->ean,
                'barcode' => $this->variantDto->barcode,
                'serial_number' => $this->variantDto->serial_number,
                'weight' => $this->variantDto->weight ?? 0,
                'is_published' => $this->variantDto->is_published ?? true,
                'is_taxable' => $this->variantDto->is_taxable ?? $existingVariant?->is_taxable ?? true,
                'tax_category' => $this->variantDto->tax_category ?? $existingVariant?->tax_category,
                'tax_code_override' => $this->variantDto->tax_code_override ?? $existingVariant?->tax_code_override,
                'tax_code_id' => $this->variantDto->tax_code_id ?? $existingVariant?->tax_code_id,
            ]
        );

        if ($this->runWorkflow) {
            $variant->product->fireWorkflow(
                WorkflowEnum::UPDATED->value,
                true
            );
        }

        return $variant;
    }
}
