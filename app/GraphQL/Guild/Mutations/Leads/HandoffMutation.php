<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Leads;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Guild\Leads\Handoffs\Actions\MoveHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Actions\RespondToHandoffAction;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResponseEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;

class HandoffMutation
{
    use ResolvesActingContext;

    public function respond(mixed $rootValue, array $request): Handoff
    {
        $ctx = $this->actingContext();

        return new RespondToHandoffAction(
            $this->handoff($request),
            $ctx->user,
            HandoffResponseEnum::from(strtolower((string) $request['response'])),
            $request['reason'] ?? null
        )->execute();
    }

    public function move(mixed $rootValue, array $request): Handoff
    {
        $ctx = $this->actingContext();

        return new MoveHandoffAction(
            $this->handoff($request),
            HandoffStageKindEnum::from(strtolower((string) $request['stage'])),
            $ctx->user,
            $request['reason'] ?? null
        )->execute();
    }

    private function handoff(array $request): Handoff
    {
        $ctx = $this->actingContext();

        /** @var Handoff $handoff */
        $handoff = Handoff::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return $handoff;
    }
}
