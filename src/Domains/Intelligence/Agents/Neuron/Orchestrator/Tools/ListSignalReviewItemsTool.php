<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Orchestrator\Tools;

use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'List Signal Review Items', category: 'nervous_system', readOnly: true)]
final class ListSignalReviewItemsTool extends SignalReviewTool
{
    protected string $name = 'list_signal_review_items';
    private const int CONTENT_PAGE_SIZE = 4000;

    protected ?string $description = 'List pending topics for the current approver or read one topic in full with item_id.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Maximum topics, default 10, capped at 25.',
                required: false,
            ),
            new ToolProperty(
                name: 'message_id',
                type: PropertyType::INTEGER,
                description: 'Restrict to this review card when replying in its thread.',
                required: false,
            ),
            new ToolProperty(
                name: 'before_id',
                type: PropertyType::INTEGER,
                description: 'For the next page pass next_before_id.',
                required: false,
            ),
            new ToolProperty(
                name: 'item_id',
                type: PropertyType::INTEGER,
                description: 'Read this pending item only, including up to 4000 characters of content.',
                required: false,
            ),
            new ToolProperty(
                name: 'content_offset',
                type: PropertyType::INTEGER,
                description: 'With item_id, pass next_content_offset to continue reading. Defaults to zero.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        ?int $limit = null,
        ?int $message_id = null,
        ?int $before_id = null,
        ?int $item_id = null,
        ?int $content_offset = null,
    ): array {
        $limit = min(25, max(1, $limit ?? 10));
        $items = [];
        $reviews = SignalReview::query()->fromApp($this->app)->fromCompany($this->company->getId())
            ->notDeleted()->where('state', 'pending')
            ->when($message_id !== null, fn ($q) => $q->where('approval_message_id', $message_id));
        $pending = SignalReviewItem::query()->fromApp($this->app)->fromCompany($this->company->getId())
            ->notDeleted()->whereNotIn('status', Status::TERMINAL)
            ->whereIn('review_id', (clone $reviews)->select('id'))
            ->when($item_id !== null, fn ($q) => $q->whereKey($item_id))
            ->when($before_id !== null, fn ($q) => $q->where('id', '<', $before_id))
            ->lazyByIdDesc(25);
        $review = null;
        $allowed = false;
        foreach ($pending as $item) {
            if ($review?->getId() !== $item->review_id) {
                $review = (clone $reviews)->find($item->review_id);

                try {
                    $allowed = $review && $this->resolver($review)->canReview($review);
                } catch (ValidationException|ModelNotFoundException) {
                    $allowed = false;
                }
            }
            if (! $review || ! $allowed) {
                continue;
            }
            if (count($items) === $limit) {
                return ['items' => $items, 'has_more' => true, 'next_before_id' => $items[$limit - 1]['item_id']];
            }
            $topic = [
                'message_id' => $review->approval_message_id,
                'signal' => $review->original_signal['title'],
                'topic' => $item->segment_index ?: 1,
                'item_id' => $item->getId(),
                'title' => $item->title,
                'excerpt' => $item->excerpt(),
                'target_type' => $item->suggested_project_id ? 'project' : $item->record_type,
                'target_id' => $item->suggested_project_id ?? $item->record_id,
                'suggested_name' => $item->suggested_name,
                'confidence' => $item->confidence,
            ];
            if ($item_id !== null) {
                $offset = max(0, $content_offset ?? 0);
                $topic['content'] = mb_substr($item->content, $offset, self::CONTENT_PAGE_SIZE);
                $next = $offset + mb_strlen($topic['content']);
                $topic['next_content_offset'] = $next < mb_strlen($item->content) ? $next : null;
            }
            $items[] = $topic;
        }

        return ['items' => $items, 'has_more' => false];
    }
}
