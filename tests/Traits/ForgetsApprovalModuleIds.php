<?php

declare(strict_types=1);

namespace Tests\Traits;

use ReflectionProperty;

trait ForgetsApprovalModuleIds
{
    protected function forgetApprovalModuleIds(string $model): void
    {
        new ReflectionProperty($model, 'approvalSystemModuleIds')->setValue(null, []);
    }
}
