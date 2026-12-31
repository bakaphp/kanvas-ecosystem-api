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

class UpdateVariantsAction
{
    protected bool $runWorkflow = true;

    public function __construct(
        protected Variants $variant,
        protected VariantsDto $variantDto,
        protected UserInterface $user
    ) {
    }

    public function disableWorkflow(): static
    {
        $this->runWorkflow = false;

        return $this;
    }

    public function execute(): Variants
    {
        CompaniesRepository::userAssociatedToCompany(
            $this->variantDto->product->company,
            $this->user
        );

        $writable = $this->variant->product->isWritableBy($this->user)
            && $this->variantDto->product->isWritableBy($this->user);

        if (! $writable) {
            throw new AuthorizationException('You are not allowed to modify this product');
        }

        TaxCategory::assertCodesExist($this->variant->app, $this->variantDto->tax_category);

        $validator = Validator::make(
            ['sku' => $this->variantDto->sku],
            ['sku' => new UniqueSkuRule($this->variant->app, $this->variant->company, $this->variant)]
        );

        if ($validator->fails()) {
            throw new ValidationException($validator->messages()->__toString());
        }

        $this->variant->update(
            [
                'name' => $this->variantDto->name,
                'slug' => $this->variantDto->slug ?? $this->variant->slug ?? Str::slug($this->variantDto->name),
                'sku' => $this->variantDto->sku,
                'users_id' => $this->user->isAdmin() ? $this->variant->users_id : $this->user->getId(),
                'description' => $this->variantDto->getDescription() ?? $this->variant->description,
                'short_description' => $this->variantDto->short_description ?? $this->variant->short_description,
                'html_description' => ! empty($this->variantDto->html_description)
                    ? $this->variantDto->html_description
                    : (! empty($this->variant->html_description)
                        ? $this->variant->html_description
                        : (! empty($this->variantDto->getDescription())
                            ? $this->variantDto->getDescription()
                            : $this->variant->description)),
                'status_id' => $this->variantDto->status_id ?? $this->variant->status_id,
                'ean' => $this->variantDto->ean ?? $this->variant->ean,
                'barcode' => $this->variantDto->barcode ?? $this->variant->barcode,
                'serial_number' => $this->variantDto->serial_number ?? $this->variant->serial_number,
                'weight' => $this->variantDto->weight ?? $this->variant->weight ?? 0,
                'is_published' => $this->variantDto->is_published ?? $this->variant->is_published,
                'is_taxable' => $this->variantDto->is_taxable ?? $this->variant->is_taxable,
                'tax_category' => $this->variantDto->tax_category ?? $this->variant->tax_category,
                'tax_code_override' => $this->variantDto->tax_code_override ?? $this->variant->tax_code_override,
                'tax_code_id' => $this->variantDto->tax_code_id ?? $this->variant->tax_code_id,
            ]
        );

        if (! empty($this->variantDto->files)) {
            $this->variant->addMultipleFilesFromUrl($this->variantDto->files);
        }

        if ($this->runWorkflow && $this->variant->product?->shouldBeSearchable() === true) {
            $this->variant->product->searchable();
        }

        if ($this->runWorkflow) {
            $this->variant->product?->fireWorkflow(
                WorkflowEnum::UPDATED->value,
                true
            );
        }

        return $this->variant;
    }
}
