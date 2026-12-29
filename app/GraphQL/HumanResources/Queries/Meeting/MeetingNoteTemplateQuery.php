<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Queries\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\HumanResources\Meetings\Templates\Services\MeetingNoteTemplateService;
use Kanvas\HumanResources\Meetings\Templates\Support\ResolvedMeetingNoteTemplate;

class MeetingNoteTemplateQuery
{
    use ResolvesActingContext;

    /**
     * @return list<ResolvedMeetingNoteTemplate>
     */
    public function list(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return array_values(new MeetingNoteTemplateService()->listFor($ctx->app, $ctx->company));
    }
}
