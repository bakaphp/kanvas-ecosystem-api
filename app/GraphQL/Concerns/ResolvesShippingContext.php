<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Souk\Shipping\Actions\ResolveShippingContextAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingContext;

trait ResolvesShippingContext
{
    protected function shippingContext(): ShippingContext
    {
        return new ResolveShippingContextAction(
            app: app(Apps::class),
            user: auth()->user(),
            branch: app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null,
        )->executeOrFail();
    }
}
