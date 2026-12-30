<?php

declare(strict_types=1);

namespace Kanvas\Models\Concerns;

use Kanvas\NervousSystem\Ledger\Traits\EmitsNervousSystemEvents;

trait RecordsModelEvents
{
    use EmitsNervousSystemEvents;
}
