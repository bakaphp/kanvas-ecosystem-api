<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Booking;

use Illuminate\Http\Client\RequestException;
use Kanvas\Connectors\Dhl\Actions\BuildDhlRatesPayloadAction;
use Kanvas\Connectors\Dhl\Actions\BuildDhlShipmentPayloadAction;
use Kanvas\Connectors\Dhl\Client;
use Kanvas\Connectors\Dhl\DataTransferObject\Consignee;
use Kanvas\Connectors\Dhl\Enums\ConfigurationEnum;
use Kanvas\Connectors\Dhl\Enums\CustomFieldEnum;
use Kanvas\Connectors\Dhl\Enums\CustomsAttributeEnum;
use Kanvas\Connectors\Dhl\Exceptions\DhlBookingException;
use Kanvas\Connectors\Dhl\Providers\DhlShippingProvider;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\AttachShipmentDocumentAction;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\BookedShipment;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\ShipmentDocument;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Override;

class DhlShippingCarrier implements ShippingCarrier
{
    public const string LABEL_FIELD = 'dhl-label';
    public const string INVOICE_FIELD = 'dhl-commercial-invoice';
    public const array DOCUMENT_FIELDS = [
        'label' => self::LABEL_FIELD,
        'invoice' => self::INVOICE_FIELD,
    ];
    public const string PAST_PICKUP_CUTOFF = '5001:';

    #[Override]
    public function provider(): string
    {
        return DhlShippingProvider::NAME;
    }

    #[Override]
    public function bookingStateField(): string
    {
        return CustomFieldEnum::BOOKING_STATE->value;
    }

    #[Override]
    public function exceptionClass(): string
    {
        return DhlBookingException::class;
    }

    #[Override]
    public function prepare(Order $order): array
    {
        $meta = $this->quoteMeta($order);
        $consignee = Consignee::fromOrder($order);

        if ($consignee->missingFields() !== []) {
            throw DhlBookingException::missingConsigneeData($consignee->missingFields());
        }

        $this->assertCustomsData($order, $consignee);

        return ['meta' => $meta, 'consignee' => $consignee];
    }

    #[Override]
    public function book(Order $order, array $prepared): BookedShipment
    {
        try {
            return $this->shipment($this->sendShipment($order, $prepared));
        } catch (RequestException $exception) {
            if (! $this->isPastPickupCutoff($exception)) {
                $this->failBooking($exception);
            }
        }

        try {
            return $this->shipment($this->sendShipment($order, $prepared, nextBusinessDay: true));
        } catch (RequestException $exception) {
            $this->failBooking($exception);
        }
    }

    #[Override]
    public function lookup(Order $order): ?BookedShipment
    {
        return null;
    }

    #[Override]
    public function attachDocument(Order $order, ShipmentDocument $document): void
    {
        app(AttachShipmentDocumentAction::class)->execute(
            $order,
            $document->base64Content,
            $document->fileName,
            $document->field
        );
    }

    #[Override]
    public function afterBooked(Order $order, BookedShipment $shipment): void
    {
        $order->set(
            CustomFieldEnum::DISPATCH_CONFIRMATION_NUMBER->value,
            $shipment->response['dispatchConfirmationNumber'] ?? null
        );
    }

    private function sendShipment(Order $order, array $prepared, bool $nextBusinessDay = false): array
    {
        $payload = new BuildDhlShipmentPayloadAction(
            $order,
            $prepared['consignee'],
            $prepared['meta'],
            $nextBusinessDay
        )->execute();

        return new Client($order->company)->createShipment($payload, (string) $order->uuid);
    }

    private function shipment(array $response): BookedShipment
    {
        $trackingNumber = (string) $response['shipmentTrackingNumber'];

        return new BookedShipment(
            trackingNumber: $trackingNumber,
            trackingUrl: $response['trackingUrl'] ?? null,
            carrierCharge: $this->billedCharge($response),
            documents: $this->documents($response, $trackingNumber),
            response: $response,
        );
    }

    private function documents(array $response, string $trackingNumber): array
    {
        $documents = [];

        foreach ($response['documents'] ?? [] as $document) {
            $field = self::DOCUMENT_FIELDS[$document['typeCode'] ?? ''] ?? null;

            if ($field === null || empty($document['content'])) {
                continue;
            }

            $documents[] = new ShipmentDocument(
                field: $field,
                fileName: "{$field}-{$trackingNumber}.pdf",
                base64Content: $document['content'],
            );
        }

        return $documents;
    }

    private function billedCharge(array $response): ?float
    {
        $billed = collect($response['shipmentCharges'] ?? [])->firstWhere('currencyType', 'BILLC');

        return isset($billed['price']) ? (float) $billed['price'] : null;
    }

    private function isPastPickupCutoff(RequestException $exception): bool
    {
        return $exception->response->clientError()
            && collect((array) $exception->response->json('additionalDetails', []))
                ->contains(
                    fn (mixed $detail): bool => is_string($detail) && str_starts_with($detail, self::PAST_PICKUP_CUTOFF)
                );
    }

    private function failBooking(RequestException $exception): never
    {
        if (! $exception->response->clientError()) {
            throw $exception;
        }

        $detail = (string) ($exception->response->json('detail') ?? $exception->getMessage());
        $additional = array_filter((array) $exception->response->json('additionalDetails', []), 'is_string');

        throw DhlBookingException::rejected(trim($detail . ' ' . implode('; ', $additional)));
    }

    private function assertCustomsData(Order $order, Consignee $consignee): void
    {
        if (! BuildDhlRatesPayloadAction::crossesBorder($order->company, $consignee->countryCode)) {
            return;
        }

        $missing = [];

        foreach ($order->items as $item) {
            $fields = $item->variant === null ? ['variant'] : CustomsAttributeEnum::missingFor($item->variant);

            if ($fields !== []) {
                $missing[(string) $item->product_name] = $fields;
            }
        }

        if ($missing !== []) {
            throw DhlBookingException::missingCustomsData($missing);
        }
    }

    private function quoteMeta(Order $order): array
    {
        $meta = (array) ($order->metadata['shipping'][ShippingConditionEnum::BOOKING_META->value] ?? []);

        if (empty($meta['product_code']) || empty($meta['signature_code'])) {
            throw DhlBookingException::quoteChanged('the order carries no DHL product code');
        }

        $configured = ConfigurationEnum::SIGNATURE_SERVICE->valueFor($order->company);

        if ($meta['signature_code'] !== $configured) {
            throw DhlBookingException::quoteChanged("quoted with {$meta['signature_code']}, configured {$configured}");
        }

        return $meta;
    }
}
