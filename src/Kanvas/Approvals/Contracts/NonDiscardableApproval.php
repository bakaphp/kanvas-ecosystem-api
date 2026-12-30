<?php

declare(strict_types=1);

namespace Kanvas\Approvals\Contracts;

interface NonDiscardableApproval
{
    public static function requiresItemResolution(): bool;
}
