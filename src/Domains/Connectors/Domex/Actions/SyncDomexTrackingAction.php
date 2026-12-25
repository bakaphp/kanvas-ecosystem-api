<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Booking\DomexShippingCarrier;
use Kanvas\Connectors\Domex\Client;
use Kanvas\Connectors\Domex\Enums\CustomFieldEnum;
use Kanvas\Connectors\Domex\Enums\DomexStatusEnum;
use Kanvas\Connectors\Domex\Providers\DomexShippingProvider;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Tracking\Actions\ApplyTrackingEventsAction;
use Kanvas\Souk\Shipping\Tracking\Actions\FindTrackableOrdersAction;
use Kanvas\Souk\Shipping\Tracking\DataTransferObject\TrackingEvent;
use Throwable;

class SyncDomexTrackingAction
{
    public const string STATUS_PATH = '/Courier/PaquetesEstatus';

    public function __construct(protected AppInterface $app, protected Companies $company)
    {
    }

    public function execute(): array
    {
        $summary = ['polled' => 0, 'transitioned' => 0];
        $client = new Client($this->company);
        $orders = new FindTrackableOrdersAction($this->app, $this->company, new DomexShippingCarrier())->execute();

        foreach ($orders as $order) {
            try {
                $rows = $client->get(self::STATUS_PATH, [
                    'PaqueteID' => $order->tracking_client_id,
                    'FechaFormato' => 'UTC',
                ]);
                $summary['polled']++;
                $summary['transitioned'] += (int) ($this->apply($order, $rows) !== null);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $summary;
    }

    private function apply(Order $order, array $rows): ?TrackingEvent
    {
        $order->set(CustomFieldEnum::TRACKING->value, $rows);
        $order->set(CustomFieldEnum::TRACKING_UPDATED_AT->value, Carbon::now()->toIso8601String());

        $events = collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row) && ! empty($row['EstatusID']) && ! empty($row['Fecha']))
            ->map(function (array $row): TrackingEvent {
                $code = DomexStatusEnum::fromCode($row['EstatusID']);
                $location = Str::trimToNull($row['CiudadNombre'] ?? null)
                    ?? Str::trimToNull($row['LocalidadID'] ?? null);

                return new TrackingEvent(
                    rawCode: trim((string) $row['EstatusID']),
                    occurredAt: Carbon::parse($row['Fecha'] . ($row['ZonaHoraria'] ?? ''))->utc(),
                    status: $code?->shippingStatus(),
                    orderStatus: $code?->orderStatus(),
                    description: Str::trimToNull($row['EstatusNombre'] ?? null),
                    location: $location,
                );
            })
            ->values()
            ->all();

        return new ApplyTrackingEventsAction($order, DomexShippingProvider::NAME, $events)->execute();
    }
}
