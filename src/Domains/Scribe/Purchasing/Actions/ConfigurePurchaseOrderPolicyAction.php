<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\Actions;

use Baka\Support\Money;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;
use Kanvas\Users\Models\Users;

/** Changes the company's purchase order policy; a field left out keeps its value, sent approval levels replace the old ones. */
class ConfigurePurchaseOrderPolicyAction
{
    private const array PERCENT_FIELDS = ['over_receipt_tolerance_percent', 'price_tolerance_percent'];

    /**
     * @param array<string, mixed> $changes
     */
    public function __construct(
        protected readonly Companies $company,
        protected readonly array $changes,
        protected readonly Users $actor,
    ) {
    }

    public function execute(): PurchaseOrderPolicy
    {
        return PurchaseOrderPolicy::whileLevelsAreStable($this->company, $this->save(...));
    }

    private function save(): PurchaseOrderPolicy
    {
        $stored = PurchaseOrderPolicy::forCompany($this->company)->toArray();
        $updated = $this->applyChanges($stored);
        $policy = PurchaseOrderPolicy::fromArray($updated);

        $this->assertLevels($policy);

        if (array_key_exists('approval_levels', $this->changes)) {
            new SyncPurchaseOrderApprovalStepsAction($this->company, $policy, $this->actor)->execute();
        }

        $this->company->set(PurchaseOrderPolicy::SETTING, $policy->toArray());

        return $policy;
    }

    /**
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    private function applyChanges(array $stored): array
    {
        foreach (self::PERCENT_FIELDS as $field) {
            if (array_key_exists($field, $this->changes)) {
                $stored[$field] = $this->percent($field, $this->changes[$field]);
            }
        }

        foreach (['creator_cannot_approve', 'approval_currency', 'approval_levels'] as $field) {
            if (array_key_exists($field, $this->changes)) {
                $stored[$field] = $this->changes[$field];
            }
        }

        return $stored;
    }

    private function percent(string $field, mixed $value): float
    {
        if (! is_numeric($value) || $value < 0 || $value > 100) {
            throw new ValidationException($field . ' must be a percent between 0 and 100.');
        }

        return (float) $value;
    }

    private function assertLevels(PurchaseOrderPolicy $policy): void
    {
        if ($policy->approvalLevels === []) {
            return;
        }

        if ($policy->approvalCurrency === null || ! Money::isCurrencyCode($policy->approvalCurrency)) {
            throw new ValidationException('Approval levels need approval_currency, a 3-letter currency code.');
        }

        $amounts = array_column($policy->approvalLevels, 'from_amount');

        if (array_any($amounts, static fn (string $amount): bool => ! Money::of($amount)->isPositive()) || count(array_unique($amounts)) !== count($amounts)) {
            throw new ValidationException('Each approval level needs its own from_amount above 0.');
        }
    }
}
