<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Actions;

use Baka\Support\Money;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Souk\Shipping\Actions\BuildShipmentRequestAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingRecipient;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;

class BuildDomexOrderPayloadAction
{
    public const string DOMINICAN_REPUBLIC_ID = '214';
    public const string CONTAINER_ID = '02';
    public const float POUNDS_PER_KILOGRAM = 2.20462;

    public function __construct(
        protected Order $order,
        protected ShippingRecipient $recipient,
        protected string $provinceCode,
        protected string $freightId,
    ) {
    }

    public static function reference(Order $order): string
    {
        return (string) $order->order_number;
    }

    public function execute(): array
    {
        $products = $this->order->items->map(fn (OrderItem $item): array => $this->product($item))->values();
        $currency = (string) ($this->order->metadata['shipping'][ShippingConditionEnum::CURRENCY->value] ?? '');

        return array_filter([
            'numero' => self::reference($this->order),
            'fechaDocumento' => Carbon::now()->format('Ymd'),
            'fleteID' => $this->freightId,
            'enviaID' => ConfigurationEnum::USERNAME->valueFor($this->order->company),
            'enviaNombre' => (string) $this->order->company->name,
            'recibeNombre' => $this->recipient->fullName,
            'recibeDireccion' => trim($this->recipient->addressLine1 . ' ' . $this->recipient->addressLine2),
            'recibePaisID' => self::DOMINICAN_REPUBLIC_ID,
            'recibeProvinciaID' => $this->provinceCode,
            'recibeCiudadID' => $this->recipient->city,
            'recibeSectorID' => $this->sector(),
            'recibeTelCelular' => $this->recipient->phone,
            'recibeEmail' => $this->recipient->email,
            'monedaID' => strtoupper(trim($currency)),
            'totalNeto' => Money::cents(Money::sum(...$products->pluck('neto')->all())),
            'productos' => $products->all(),
            'Paquetes' => [$this->package()],
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function sector(): ?string
    {
        $county = $this->recipient->county;
        $otherPlaces = [$this->recipient->city, $this->recipient->state];

        return array_any(
            $otherPlaces,
            fn (?string $place): bool => mb_strtolower((string) $place) === mb_strtolower((string) $county)
        ) ? null : $county;
    }

    private function product(OrderItem $item): array
    {
        $price = Money::cents($item->getPrice());
        $total = Money::cents(Money::of($price)->multipliedBy((int) $item->quantity));

        return [
            'productoNombre' => (string) $item->product_name,
            'cantidad' => (int) $item->quantity,
            'unidadID' => 'UN',
            'piezas' => (int) $item->quantity,
            'precio' => $price,
            'bruto' => $total,
            'pctDesc' => 0,
            'descuento' => 0,
            'pctImp' => 0,
            'impuesto' => 0,
            'neto' => $total,
            'contenedorID' => self::CONTAINER_ID,
        ];
    }

    private function package(): array
    {
        return [
            'paqueteNo' => '0001',
            'cantidad' => 1,
            'contenedorID' => self::CONTAINER_ID,
            'contenido' => $this->order->items->pluck('product_name')->filter()->implode(', '),
            'piezas' => (int) $this->order->items->sum('quantity'),
            'peso' => $this->pounds(),
            'unidadID' => 'LBS',
            'largo' => 0,
            'ancho' => 0,
            'alto' => 0,
            'volumen' => 0,
        ];
    }

    private function pounds(): float
    {
        $kilograms = (float) $this->order->items->sum(
            fn (OrderItem $item): float => $item->variant === null
                ? BuildShipmentRequestAction::MISSING_WEIGHT * (float) $item->quantity
                : BuildShipmentRequestAction::shippableWeight($item->variant) * (float) $item->quantity
        );

        return round($kilograms * self::POUNDS_PER_KILOGRAM, 2);
    }
}
