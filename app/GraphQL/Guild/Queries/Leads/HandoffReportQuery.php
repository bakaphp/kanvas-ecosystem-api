<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries\Leads;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffReportService;

class HandoffReportQuery
{
    use ResolvesActingContext;

    /**
     * @return Collection<int, Handoff>
     */
    public function byOwner(mixed $rootValue, array $request): Collection
    {
        $ctx = $this->actingContext();

        return HandoffReportService::byOwner(
            app: $ctx->app,
            company: $ctx->company,
            from: Carbon::parse($request['from']),
            to: Carbon::parse($request['to']),
            usersId: isset($request['users_id']) ? (int) $request['users_id'] : null,
        );
    }
}
