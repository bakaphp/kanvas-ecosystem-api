<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Enums;

use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;

enum DomexStatusEnum: string
{
    case ORDER_RECEIVED = 'ORD';
    case ORDER_PREPARED = 'OEP';
    case PICKUP_SCHEDULED = 'Pago Confirmado';
    case PICKED_UP = 'CDR';
    case AT_DISTRIBUTION_CENTER = 'RCD';
    case BAGGED = 'Embalijado';
    case TRANSFERRED = 'Transferido';
    case TRANSFER_STARTED = 'ITE';
    case TRANSFER_COMPLETED = 'CTE';
    case AT_TERMINAL = 'Auditoría';
    case LOCATED = 'Ubicado';
    case AVAILABLE = 'Disponible';
    case DESTINATION_CHANGED = 'Cambio Destino';
    case IN_TRANSIT = 'En Tránsito';
    case OUT_FOR_DELIVERY = 'En Delivery';
    case WITH_COURIER = 'Despachado';
    case READY_FOR_PICKUP = 'PASAR A RETIRAR';
    case READY_FOR_PICKUP_3_DAYS = 'PASAR A RETIRAR_D03';
    case READY_FOR_PICKUP_5_DAYS = 'PASAR A RETIRAR_D05';
    case READY_FOR_PICKUP_7_DAYS = 'PASAR A RETIRAR_D07';
    case READY_FOR_PICKUP_14_DAYS = 'PASAR A RETIRAR_D14';
    case READY_FOR_PICKUP_40_DAYS = 'PASAR A RETIRAR_D40';
    case FAILED_ATTEMPT = 'EIF';
    case CONTACTING_RECIPIENT = 'En Proceso De Contacto';
    case BACK_WRONG_ADDRESS = 'Devuelto - Dirección Incorrecta';
    case BACK_NOT_INTERESTED = 'Devuelto - No Interesa';
    case BACK_PENDING = 'Devuelto - Pendiente';
    case BACK_VISITED = 'Devuelto - Visitado Sin Éxito';
    case DELIVERED = 'CDE';
    case DELIVERED_TEXT = 'Entregado';
    case RETURNED_TO_SENDER = 'ORT';

    public static function fromCode(?string $code): ?self
    {
        return self::tryFrom(trim((string) $code));
    }

    public function orderStatus(): ?DeliveryOrderStatusEnum
    {
        return match ($this) {
            self::DELIVERED, self::DELIVERED_TEXT => DeliveryOrderStatusEnum::DELIVERED,
            self::RETURNED_TO_SENDER => DeliveryOrderStatusEnum::RETURNED,
            default => null,
        };
    }

    public function shippingStatus(): ShippingStatusEnum
    {
        return match ($this) {
            self::ORDER_RECEIVED, self::ORDER_PREPARED, self::PICKUP_SCHEDULED => ShippingStatusEnum::BOOKED,
            self::OUT_FOR_DELIVERY,
            self::WITH_COURIER,
            self::READY_FOR_PICKUP,
            self::READY_FOR_PICKUP_3_DAYS,
            self::READY_FOR_PICKUP_5_DAYS,
            self::READY_FOR_PICKUP_7_DAYS,
            self::READY_FOR_PICKUP_14_DAYS,
            self::READY_FOR_PICKUP_40_DAYS => ShippingStatusEnum::OUT_FOR_DELIVERY,
            self::FAILED_ATTEMPT,
            self::CONTACTING_RECIPIENT,
            self::BACK_WRONG_ADDRESS,
            self::BACK_NOT_INTERESTED,
            self::BACK_PENDING,
            self::BACK_VISITED => ShippingStatusEnum::EXCEPTION,
            self::DELIVERED, self::DELIVERED_TEXT => ShippingStatusEnum::DELIVERED,
            self::RETURNED_TO_SENDER => ShippingStatusEnum::RETURNED,
            default => ShippingStatusEnum::IN_TRANSIT,
        };
    }
}
