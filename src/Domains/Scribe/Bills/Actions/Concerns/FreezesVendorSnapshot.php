<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Bills\Actions\Concerns;

use Baka\Contracts\PayeeInterface;
use Kanvas\Scribe\Bills\Models\Bill;

trait FreezesVendorSnapshot
{
    /**
     * A snapshot value the bill already carries (what the vendor's own document said) wins over the live vendor.
     */
    protected function freezeVendorSnapshot(Bill $bill, PayeeInterface $vendor): void
    {
        $bill->vendor_organization_id = $vendor->getPayeeId();
        $bill->vendor_display_name = $bill->vendor_display_name ?? $vendor->getPayeeDisplayName();
        $bill->vendor_legal_name = $bill->vendor_legal_name ?? $vendor->getPayeeLegalName();
        $bill->vendor_tax_id = $bill->vendor_tax_id ?? $vendor->getPayeeTaxId();
        $bill->vendor_email = $bill->vendor_email ?? $vendor->getPayeeEmail();
        $bill->vendor_address_snapshot = $bill->vendor_address_snapshot ?? $vendor->getPayeeAddressArray();
    }
}
