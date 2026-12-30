<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Booking;

use Baka\Support\Str;
use Illuminate\Http\Client\RequestException;
use Kanvas\Connectors\Domex\Actions\BuildDomexOrderPayloadAction;
use Kanvas\Connectors\Domex\Client;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Connectors\Domex\Enums\CustomFieldEnum;
use Kanvas\Connectors\Domex\Exceptions\DomexBookingException;
use Kanvas\Connectors\Domex\Providers\DomexShippingProvider;
use Kanvas\Connectors\Domex\Support\DomexProvinces;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\AttachShipmentDocumentAction;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\BookedShipment;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\ShipmentDocument;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingRecipient;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Override;
use RuntimeException;
use Throwable;

class DomexShippingCarrier implements ShippingCarrier
{
    public const string LABEL_FIELD = 'domex-label';
    public const string COMPANY_ID = '01';
    public const string ORDERS_PATH = '/Logistica/Ordenes';
    public const string LOOKUP_PATH = '/Logistica/CheckPointTrack';
    public const string LABEL_PATH = '/Sistema/ImpresionURL';
    public const string LABEL_OBJECT = 'TT007-04';

    #[Override]
    public function provider(): string
    {
        return DomexShippingProvider::NAME;
    }

    #[Override]
    public function bookingStateField(): string
    {
        return CustomFieldEnum::BOOKING_STATE->value;
    }

    #[Override]
    public function exceptionClass(): string
    {
        return DomexBookingException::class;
    }

    #[Override]
    public function prepare(Order $order): array
    {
        $recipient = ShippingRecipient::fromOrder($order);
        $missing = array_keys(array_filter([
            'name' => $recipient->fullName,
            'phone' => $recipient->phone,
            'address' => $recipient->addressLine1,
            'province' => $recipient->state,
        ], fn (?string $value): bool => $value === null));

        if ($missing !== []) {
            throw DomexBookingException::missingRecipientData($missing);
        }

        $provinceCode = DomexProvinces::codeFor($recipient->state)
            ?? throw DomexBookingException::provinceNotMapped((string) $recipient->state);
        $freightId = Str::trimToNull($order->metadata['shipping'][ShippingConditionEnum::SERVICE->value] ?? null)
            ?? throw DomexBookingException::missingProduct();

        return [
            'payload' => new BuildDomexOrderPayloadAction(
                order: $order,
                recipient: $recipient,
                provinceCode: $provinceCode,
                freightId: $freightId,
            )->execute(),
        ];
    }

    #[Override]
    public function book(Order $order, array $prepared): BookedShipment
    {
        try {
            $response = new Client($order->company)->post(self::ORDERS_PATH, $prepared['payload']);
        } catch (RequestException $exception) {
            if (! $exception->response->clientError()) {
                throw $exception;
            }

            $detail = Str::trimToNull($exception->response->body()) ?? $exception->getMessage();

            throw DomexBookingException::rejected($detail);
        }

        $keys = $this->keys((array) ($response[0] ?? []))
            ?? throw new RuntimeException('Domex answered the order without a guide');

        return $this->shipment($order, $keys);
    }

    #[Override]
    public function lookup(Order $order): ?BookedShipment
    {
        $found = new Client($order->company)->get(self::LOOKUP_PATH, [
            'CompaniaID' => self::COMPANY_ID,
            'ClienteID' => ConfigurationEnum::USERNAME->valueFor($order->company),
            'Tracking' => BuildDomexOrderPayloadAction::reference($order),
        ]);
        $keys = $this->keys($found);

        return $keys === null ? null : $this->shipment($order, $keys);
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
        $order->set(CustomFieldEnum::ORDER_KEYS->value, $shipment->response);
    }

    private function keys(array $row): ?array
    {
        $guide = Str::trimToNull($row['Referencia'] ?? null);

        if ($guide === null || empty($row['TransaccionID'])) {
            return null;
        }

        return [
            'guide' => $guide,
            'companiaID' => (string) ($row['CompaniaID'] ?? self::COMPANY_ID),
            'oficinaID' => (string) ($row['OficinaID'] ?? ''),
            'transaccionID' => (int) $row['TransaccionID'],
            'documentoID' => (string) ($row['DocumentoID'] ?? ''),
        ];
    }

    private function shipment(Order $order, array $keys): BookedShipment
    {
        return new BookedShipment(
            trackingNumber: $keys['guide'],
            documents: array_values(array_filter([$this->label($order, $keys)])),
            response: $keys,
        );
    }

    private function label(Order $order, array $keys): ?ShipmentDocument
    {
        try {
            $label = new Client($order->company)->get(self::LABEL_PATH, [
                'ObjetoImpresionID' => self::LABEL_OBJECT,
                'FormatoTipoID' => 'pdf',
                'Parametros' => json_encode([
                    ['ParametroID' => 'CompaniaID', 'ParametroValor' => $keys['companiaID']],
                    ['ParametroID' => 'OficinaID', 'ParametroValor' => $keys['oficinaID']],
                    ['ParametroID' => 'TransaccionID', 'ParametroValor' => (string) $keys['transaccionID']],
                ]),
                'Comando' => 'b64:1',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $content = Str::trimToNull($label['Resultado'] ?? null);

        if ($content === null) {
            return null;
        }

        return new ShipmentDocument(
            field: self::LABEL_FIELD,
            fileName: self::LABEL_FIELD . '-' . $keys['guide'] . '.pdf',
            base64Content: $content,
        );
    }
}
