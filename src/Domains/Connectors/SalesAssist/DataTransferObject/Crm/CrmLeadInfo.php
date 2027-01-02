<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\DataTransferObject\Crm;

use Spatie\LaravelData\Data;

class CrmLeadInfo extends Data
{
    public function __construct(
        public readonly ?CrmCatalogRef $type = null,
        public readonly ?CrmCatalogRef $source = null,
        public readonly ?string $status = null,
        public readonly ?CrmSalesperson $salesperson = null,
        public readonly ?string $description = null,
        /** When the CRM created this lead, as the CRM wrote it. */
        public readonly ?string $created_at = null,
        /** The rest only fills the lead in: untyped, so a malformed one is left out instead of refusing the lead. */
        public readonly mixed $vehicle = null,
        public readonly mixed $trade_in = null,
        public readonly mixed $bd_agent = null,
        public readonly mixed $manager = null,
        public readonly mixed $contacted_at = null
    ) {
    }
}
