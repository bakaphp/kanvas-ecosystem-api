<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Kanvas\Connectors\Movipass\Concerns\InteractsWithAssistanceCase;
use Kanvas\Connectors\Movipass\Enums\CustomFieldEnum;
use Kanvas\Souk\Orders\Models\Order;

class GenerateRoadsideAssistancePinAction
{
    use InteractsWithAssistanceCase;

    public function __construct(
        protected readonly Order $order,
    ) {
    }

    public function execute(): string
    {
        $assistanceCase = $this->assistanceCaseFrom($this->order);
        $pin = (string) ($this->order->get(CustomFieldEnum::ROADSIDE_ASSISTANCE_PIN->value) ?? '');

        if (($assistanceCase['pin_hash'] ?? null) !== null) {
            return $pin;
        }

        // Custom fields outlive a rolled back assignment: its PIN is written back to the case, not replaced.
        $pinHash = $this->order->get(CustomFieldEnum::ROADSIDE_ASSISTANCE_PIN_HASH->value);

        if ($pinHash === null || $pin === '') {
            $pin = $this->generatePin();
            $pinHash = Hash::make($pin);
            $this->order->set(CustomFieldEnum::ROADSIDE_ASSISTANCE_PIN->value, $pin);
            $this->order->set(CustomFieldEnum::ROADSIDE_ASSISTANCE_PIN_HASH->value, $pinHash);
        }

        $assistanceCase['pin_hash'] = $pinHash;
        $assistanceCase['pin_generated_at'] = Carbon::now()->toISOString();
        $assistanceCase['pin'] = $pin;
        $this->saveAssistanceCase($this->order, $assistanceCase);

        return $pin;
    }

    private function generatePin(): string
    {
        return (string) random_int(1000, 9999);
    }
}
