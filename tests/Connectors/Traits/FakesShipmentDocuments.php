<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use ArrayObject;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\AttachShipmentDocumentAction;

trait FakesShipmentDocuments
{
    protected function fakeShipmentDocuments(): ArrayObject
    {
        $stored = new ArrayObject();

        app()->bind(AttachShipmentDocumentAction::class, fn (): AttachShipmentDocumentAction => new class ($stored) extends AttachShipmentDocumentAction {
            public function __construct(private readonly ArrayObject $stored)
            {
            }

            public function execute(
                Order $order,
                string $base64Content,
                string $fileName,
                string $field
            ): void {
                $this->stored[] = [
                    'order' => $order->getId(),
                    'file' => $fileName,
                    'field' => $field,
                    'content' => base64_decode($base64Content),
                ];
            }
        });

        return $stored;
    }
}
