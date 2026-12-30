<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Override;

final class ListSignalReviewItemsTool extends SignalReviewTool
{
    protected string $name = 'list_signal_review_items';
    protected ?string $description = 'List pending topics and suggestions the current approver can decide.';

    #[Override]
    protected function properties(): array
    {
        return [
        ];
    }

    public function __invoke(): array
    {
        $items = [];
        $reviews = SignalReview::query()->fromApp($this->app)->fromCompany($this->company)
            ->notDeleted()->where('state', 'pending')->lazyByIdDesc();
        foreach ($reviews as $review) {
            try {
                if (! $this->resolver($review)->canReview($review)) {
                    continue;
                }
            } catch (ValidationException|ModelNotFoundException) {
                continue;
            }
            $title = $review->signal()->title;
            $pending = $review->items()->whereNotIn('status', Status::TERMINAL)->get([
                'id', 'segment_index', 'title', 'suggested_project_id', 'record_type', 'record_id',
                'suggested_name', 'confidence',
            ]);
            foreach ($pending as $item) {
                $items[] = [
                    'message_id' => $review->approval_message_id,
                    'signal' => $title,
                    'topic' => $item->segment_index ?: 1,
                    'item_id' => $item->getId(),
                    'title' => $item->title,
                    'target_type' => $item->suggested_project_id ? 'project' : $item->record_type,
                    'target_id' => $item->suggested_project_id ?? $item->record_id,
                    'suggested_name' => $item->suggested_name,
                    'confidence' => $item->confidence,
                ];
            }
        }

        return ['items' => $items];
    }
}
