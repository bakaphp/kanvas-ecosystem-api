<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\Actions;

use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;

/**
 * Changes the company's purchase order policy. A field left out of the input keeps its current value.
 */
class ConfigurePurchaseOrderPolicyAction
{
    /**
     * @param array<string, mixed> $changes
     */
    public function __construct(
        protected readonly Companies $company,
        protected readonly array $changes,
    ) {
    }

    public function execute(): PurchaseOrderPolicy
    {
        $current = PurchaseOrderPolicy::forCompany($this->company)->toArray();

        foreach (array_keys($current) as $field) {
            if (array_key_exists($field, $this->changes)) {
                $current[$field] = $this->percent($field, $this->changes[$field]);
            }
        }

        $this->company->set(PurchaseOrderPolicy::SETTING, $current);

        return PurchaseOrderPolicy::fromArray($current);
    }

    private function percent(string $field, mixed $value): float
    {
        if (! is_numeric($value) || $value < 0 || $value > 100) {
            throw new ValidationException($field . ' must be a percent between 0 and 100.');
        }

        return (float) $value;
    }
}
