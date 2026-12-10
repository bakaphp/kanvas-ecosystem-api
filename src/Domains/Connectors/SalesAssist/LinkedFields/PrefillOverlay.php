<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields;

use Baka\Support\DateHelper;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;

/**
 * Whatever staff typed in the prefill wins over what was built from the lead, key by key; an empty
 * prefill value keeps the built one.
 */
class PrefillOverlay
{
    /**
     * When one of the pair is empty it takes the other's value from the PDF editor.
     */
    private const array MIRRORED_STOCK_NUMBERS = [
        'lead.sold-vehicle.stk_number' => 'lead.vehicle-info.stk_number',
        'lead.vehicle-info.stk_number' => 'lead.sold-vehicle.stk_number',
    ];

    public function __construct(
        private readonly LinkedFieldsSource $source,
    ) {
    }

    public function apply(array $fields): array
    {
        foreach ($this->prefill() as $key => $value) {
            if (DateHelper::isValid($value, 'm-d-y')) {
                $value = DateHelper::parseExact($value, 'm-d-y')->format('m/d/Y');
            }

            $fields[$key] = match (true) {
                isset($value) && $value !== '' => $value,
                isset($fields[$key]) && $fields[$key] !== '' => $fields[$key],
                default => null,
            };

            if ($key === 'lead.co-buyer.name' && empty($fields[$key])) {
                $fields[$key] = $this->source->pdf('cobuyer.name') ?: $fields[$key];
            }

            if (isset(self::MIRRORED_STOCK_NUMBERS[$key]) && empty($fields[$key])) {
                $fields[$key] = $this->source->pdf(self::MIRRORED_STOCK_NUMBERS[$key]) ?: $fields[$key];
            }

            if ($fields[$key] === 0) {
                $fields[$key] = '0.00';
            }
        }

        return $fields;
    }

    /**
     * The odometer the customer confirmed on the sold-car verification replaces the typed one.
     */
    private function prefill(): array
    {
        $prefill = $this->source->prefill();
        $verification = $this->source->submittedMessage(ActionEnum::SOLD_CAR_VERIFICATION);

        if (! empty($verification)) {
            $prefill['lead.sold-vehicle.odometer'] = $verification['data']['odometer'] ?? '';
        }

        return $prefill;
    }
}
