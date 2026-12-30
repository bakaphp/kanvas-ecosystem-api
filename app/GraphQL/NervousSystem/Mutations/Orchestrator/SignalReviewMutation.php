<?php

declare(strict_types=1);

namespace App\GraphQL\NervousSystem\Mutations\Orchestrator;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\Social\Messages\Models\Message;

final class SignalReviewMutation
{
    use ResolvesActingContext;

    public function resolve(mixed $root, array $args): Message
    {
        $context = $this->actingContext();
        $review = SignalReview::query()->fromApp($context->app)->fromCompany($context->company)->notDeleted()
            ->where('approval_message_id', (int) $args['message_id'])->firstOrFail();

        return new ResolveSignalReviewItemAction($review, $context->user)->execute(
            (int) $args['item_id'],
            isset($args['project_id']) ? (int) $args['project_id'] : null,
            $args['confirm_record'] ?? false,
        );
    }
}
