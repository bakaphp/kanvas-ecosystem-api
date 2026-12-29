<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Queries\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Usage\Services\MeetingUsageService;

class MeetingUsageQuery
{
    use ResolvesActingContext;

    /**
     * @return list<array<string, mixed>>
     */
    public function totals(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return new MeetingUsageService()->totals(
            $ctx->app,
            $ctx->company,
            isset($request['from']) ? Carbon::parse($request['from']) : null,
            isset($request['to']) ? Carbon::parse($request['to']) : null,
        );
    }
}
