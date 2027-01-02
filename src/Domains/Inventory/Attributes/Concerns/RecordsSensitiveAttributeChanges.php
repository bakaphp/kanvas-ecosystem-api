<?php

declare(strict_types=1);

namespace Kanvas\Inventory\Attributes\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Inventory\Attributes\Enums\ConfigEnum;
use Kanvas\Inventory\Attributes\Models\Attributes;
use Kanvas\Inventory\Products\Models\ProductsAttributes;
use Kanvas\Inventory\Variants\Models\VariantsAttributes;

trait RecordsSensitiveAttributeChanges
{
    private bool $isRecordingSensitiveAttributeChanges = false;

    public function recordSensitiveAttributeChanges(Closure $write, ?Attributes $attribute = null): void
    {
        $slugs = $this->isRecordingSensitiveAttributeChanges ? [] : $this->getSensitiveAttributeSlugs();

        if ($attribute !== null) {
            $slugs = array_values(array_intersect($slugs, [$attribute->slug]));
        }

        if ($slugs === []) {
            $write();

            return;
        }

        $before = $this->getSensitiveAttributeRows($slugs);
        $this->isRecordingSensitiveAttributeChanges = true;

        try {
            $write();
        } finally {
            $this->isRecordingSensitiveAttributeChanges = false;
        }

        $after = $this->getSensitiveAttributeRows($slugs);

        foreach ($before->keys()->merge($after->keys())->unique() as $attributeId) {
            $oldRow = $before->get($attributeId);
            $newRow = $after->get($attributeId);

            $this->logSensitiveAttributeChange(
                attribute: ($newRow ?? $oldRow)->attribute,
                old: $this->getAttributeRowValue($oldRow),
                new: $this->getAttributeRowValue($newRow)
            );
        }
    }

    public function logSensitiveAttributeCreated(ProductsAttributes|VariantsAttributes $row): void
    {
        $this->logSensitiveAttributeRow(row: $row, old: null, new: $row);
    }

    public function logSensitiveAttributeUpdated(ProductsAttributes|VariantsAttributes $row): void
    {
        $this->logSensitiveAttributeRow(
            row: $row,
            old: (clone $row)->setRawAttributes($row->getRawOriginal()),
            new: $row
        );
    }

    public function logSensitiveAttributeDeleted(ProductsAttributes|VariantsAttributes $row): void
    {
        $deletedRow = (clone $row)->setRawAttributes([...$row->getRawOriginal(), 'is_deleted' => 0]);

        $this->logSensitiveAttributeRow(row: $row, old: $deletedRow, new: null);
    }

    private function logSensitiveAttributeRow(
        ProductsAttributes|VariantsAttributes $row,
        ProductsAttributes|VariantsAttributes|null $old,
        ProductsAttributes|VariantsAttributes|null $new
    ): void {
        $slugs = $this->getSensitiveAttributeSlugs();

        if ($slugs === [] || ! in_array($row->attribute?->slug, $slugs, true)) {
            return;
        }

        $this->logSensitiveAttributeChange(
            attribute: $row->attribute,
            old: $this->getAttributeRowValue($old),
            new: $this->getAttributeRowValue($new)
        );
    }

    private function getSensitiveAttributeSlugs(): array
    {
        return Arr::wrap($this->app?->get(ConfigEnum::SENSITIVE_ATTRIBUTE_SLUGS->value));
    }

    private function getSensitiveAttributeRows(array $slugs): Collection
    {
        return $this->attributeValues()
            ->whereHas(
                'attribute',
                fn (Builder $query) => $query->whereIn('slug', $slugs)
            )
            ->with('attribute')
            ->get()
            ->keyBy('attributes_id');
    }

    private function getAttributeRowValue(ProductsAttributes|VariantsAttributes|null $row): ?array
    {
        if ($row === null || ($row->getAttributes()['is_deleted'] ?? false)) {
            return null;
        }

        return $row->getTranslations('value') ?: null;
    }

    private function logSensitiveAttributeChange(Attributes $attribute, ?array $old, ?array $new): void
    {
        if ($old === $new) {
            return;
        }

        $event = match (true) {
            $old === null => 'created',
            $new === null => 'deleted',
            default => 'updated',
        };

        DB::connection($this->getConnectionName())->afterCommit(
            fn () => activity('sensitive-attribute-' . $this->companies_id . '-' . $this->apps_id)
                ->performedOn($this)
                ->event($event)
                ->withChanges(['attributes' => ['value' => $new], 'old' => ['value' => $old]])
                ->withProperties(['attribute_id' => $attribute->getId(), 'attribute_slug' => $attribute->slug])
                ->log("Sensitive attribute {$event}: {$attribute->slug}")
        );
    }
}
