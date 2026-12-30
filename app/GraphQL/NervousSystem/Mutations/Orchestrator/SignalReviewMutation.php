<?php

declare(strict_types=1);

namespace App\GraphQL\NervousSystem\Mutations\Orchestrator;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\Social\Messages\Models\Message;

class SignalReviewMutation
{
    use ResolvesActingContext;

    public function resolve(mixed $root, array $request): Message
    {
        $ctx = $this->actingContext();
        $message = Message::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new ResolveSignalReviewItemAction($message, $ctx->user)->execute(
            $request['external_id'],
            isset($request['project_id']) ? (int) $request['project_id'] : null,
            targetType: $request['target_type'] ?? null,
            targetId: isset($request['target_id']) ? (int) $request['target_id'] : null,
            dismissReason: $request['dismiss_reason'] ?? null,
        );
    }
}
