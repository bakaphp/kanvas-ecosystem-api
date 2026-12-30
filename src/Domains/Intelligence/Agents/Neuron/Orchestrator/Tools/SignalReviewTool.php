<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Closure;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\TrackByInputs;
use Throwable;

abstract class SignalReviewTool extends Tool implements RequiresPersonPresent
{
    use HasConversationHuman;
    use HasKanvasContext;
    use TrackByInputs;

    protected function resolver(SignalReview $review): ResolveSignalReviewItemAction
    {
        $human = $this->conversationHuman;
        if (! $human || $human->getId() === $this->contextAgent()?->user?->getId()
            || (int) $review->companies_id !== $this->company->getId() || (int) $review->apps_id !== $this->app->getId()) {
            throw new ValidationException('A conversation approver is required.');
        }
        $message = Message::query()->fromApp($this->app)->fromCompany($review->companies_id)->notDeleted()
            ->find($review->approval_message_id) ?? throw new ValidationException('Review message unavailable.');

        return new ResolveSignalReviewItemAction($message, $human);
    }

    protected function decide(
        int $itemId,
        ?string $type = null,
        ?int $id = null,
        ?string $reason = null,
        ?Closure $create = null,
    ): array {
        try {
            $item = SignalReviewItem::query()->fromApp($this->app)->fromCompany($this->company->getId())
                ->notDeleted()->findOrFail($itemId);
            $review = SignalReview::getByIdFromCompanyApp($item->review_id, $this->company, $this->app);
            $this->resolver($review)->execute(
                externalId: $item->external_id,
                targetType: $type,
                targetId: $id,
                dismissReason: $reason,
                create: $create,
            );

            return $item->refresh()->only(['id', 'status', 'destination_type', 'destination_id']);
        } catch (ValidationException $e) {
            return ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Review item or destination unavailable.'];
        }
    }
}
