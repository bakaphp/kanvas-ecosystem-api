<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class ValidateShippingTierAction
{
    public const int MAX_NAME_LENGTH = 255;

    public const string CODE_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    public function __construct(protected ShippingTierData $data, protected ?ShippingTier $existing = null)
    {
    }

    public static function lockKey(ShippingTierData $data): string
    {
        return 'shipping-tier-codes:' . $data->app->getId() . ':' . $data->company->getId();
    }

    public function execute(): void
    {
        if ($this->data->name === '') {
            throw new ValidationException('A shipping tier needs a name');
        }

        if (mb_strlen($this->data->name) > self::MAX_NAME_LENGTH) {
            throw new ValidationException('The name cannot be longer than ' . self::MAX_NAME_LENGTH . ' characters');
        }

        if (preg_match(self::CODE_PATTERN, $this->data->code) !== 1) {
            throw new ValidationException(
                'A shipping tier code uses lowercase letters, numbers, hyphens and underscores (up to 64 characters)'
            );
        }

        if ($this->data->position < 0) {
            throw new ValidationException('position cannot be negative');
        }

        $this->assertCodeIsFree();
    }

    private function assertCodeIsFree(): void
    {
        $taken = ShippingTier::query()
            ->fromApp($this->data->app->getId())
            ->fromCompany($this->data->company->getId())
            ->notDeleted()
            ->where('code', $this->data->code)
            ->when($this->existing !== null, fn ($query) => $query->whereKeyNot($this->existing->getId()))
            ->exists();

        if ($taken) {
            throw new ValidationException('A shipping tier with the code "' . $this->data->code . '" already exists');
        }
    }
}
