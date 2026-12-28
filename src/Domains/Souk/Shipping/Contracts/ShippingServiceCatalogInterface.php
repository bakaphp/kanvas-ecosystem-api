<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Contracts;

interface ShippingServiceCatalogInterface
{
    public function services(): array;
}
