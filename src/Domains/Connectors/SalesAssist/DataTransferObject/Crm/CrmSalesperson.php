<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\DataTransferObject\Crm;

use Spatie\LaravelData\Data;

/**
 * Each CRM's driver resolves the owner by the one its page gives: Reynolds by name, VinSolutions by id.
 */
class CrmSalesperson extends Data
{
    public function __construct(
        public readonly ?string $id = null,
        public readonly ?string $name = null
    ) {
    }
}
