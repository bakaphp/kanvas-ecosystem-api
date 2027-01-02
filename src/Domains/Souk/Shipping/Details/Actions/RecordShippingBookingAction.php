<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Tiers\Actions\CheckShippingBookingMarginAction;

class RecordShippingBookingAction
{
    public const string RAW_CODE = 'booking';

    public function __construct(
        protected OrderShippingDetail $detail,
        protected ?string $trackingNumber,
        protected ?string $trackingUrl,
        protected ?float $carrierCharge = null,
        protected ?Carbon $bookedAt = null,
    ) {
    }

    public function execute(): OrderShippingDetail
    {
        $bookedAt = $this->bookedAt ?? Carbon::now();

        DB::connection('commerce')->transaction(function () use ($bookedAt): void {
            $this->detail->lockAndRefresh();

            $wasPending = $this->detail->status === ShippingStatusEnum::PENDING;

            $this->detail->tracking_number = $this->trackingNumber ?? $this->detail->tracking_number;
            $this->detail->tracking_url = $this->trackingUrl ?? $this->detail->tracking_url;
            $this->detail->carrier_charge = $this->carrierCharge ?? $this->detail->carrier_charge;
            $this->detail->booked_at ??= $bookedAt;

            if ($wasPending) {
                $this->detail->status = ShippingStatusEnum::BOOKED;
            }

            $this->detail->save();

            if ($wasPending) {
                $this->detail->events()->create([
                    'status' => ShippingStatusEnum::BOOKED,
                    'raw_code' => self::RAW_CODE,
                    'description' => null,
                    'location' => null,
                    'occurred_at' => $bookedAt,
                ]);
            }
        });

        if ($this->carrierCharge !== null) {
            new CheckShippingBookingMarginAction($this->detail)->execute();
        }

        return $this->detail;
    }
}
