<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class UpdateShippingTierAction
{
    public function __construct(protected readonly ShippingTier $tier, protected readonly ShippingTierData $data)
    {
    }

    public function execute(): ShippingTier
    {
        return Cache::lock(ValidateShippingTierAction::lockKey($this->data), 10)
            ->block(5, fn (): ShippingTier => $this->update());
    }

    private function update(): ShippingTier
    {
        DB::connection('commerce')->transaction(function (): void {
            new ValidateShippingTierAction($this->data, $this->tier)->execute();

            $codeWasChanged = $this->tier->code !== $this->data->code;
            $storedCode = ShippingTier::lockOrFail($this->tier->getId())->code;

            $this->tier->code = $this->data->code;
            $this->tier->name = $this->data->name;
            $this->tier->position = $this->data->position;
            $this->tier->is_active = $this->data->isActive;
            $this->tier->saveOrFail();

            if ($codeWasChanged) {
                $this->renameInFreeShippingRules($storedCode);
            }
        });

        return $this->tier->refresh();
    }

    private function renameInFreeShippingRules(string $previousCode): void
    {
        $previous = ShippingServiceKey::forTier($previousCode);
        $current = ShippingServiceKey::forTier($this->tier->code);

        FreeShippingRule::query()
            ->fromApp($this->tier->apps_id)
            ->fromCompany($this->tier->companies_id)
            ->notDeleted()
            ->lockForUpdate()
            ->get()
            ->filter(
                fn (FreeShippingRule $rule): bool => in_array(
                    $previous,
                    array_map(strtolower(...), $rule->services),
                    true
                )
            )
            ->each(function (FreeShippingRule $rule) use ($previous, $current): void {
                $rule->services = array_map(
                    fn (string $service): string => strtolower($service) === $previous ? $current : $service,
                    $rule->services
                );
                $rule->saveOrFail();
            });
    }
}
