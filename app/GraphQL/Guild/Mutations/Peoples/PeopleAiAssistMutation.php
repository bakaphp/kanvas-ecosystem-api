<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Peoples;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Guild\Queries\PeopleAiAssistQuery;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;

class PeopleAiAssistMutation
{
    use ResolvesActingContext;

    public function open(mixed $rootValue, array $request): ?array
    {
        $ctx = $this->actingContext();

        /** @var People $people */
        $people = People::getByIdFromCompanyApp((int) $request['people_id'], $ctx->company, $ctx->app);

        return new PeopleAiAssistQuery()->present(new PeopleAiAssistChannelService()->open($people));
    }
}
