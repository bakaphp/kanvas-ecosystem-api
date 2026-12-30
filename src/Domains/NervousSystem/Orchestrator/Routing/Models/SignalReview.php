<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Models;

use Baka\Casts\Json;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\SignalReviewApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Kanvas\Workflow\Models\ReceiverWebhook;

class SignalReview extends BaseModel
{
    use CascadeSoftDeletes;

    protected $table = 'orchestrator_signal_reviews';
    protected $cascadeDeletes = ['items'];
    protected $guarded = ['id'];
    protected $hidden = ['original_signal'];

    protected function casts(): array
    {
        return [
            'original_signal' => Json::class,
            'next_retry_at' => 'datetime',
            'owner_notified' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SignalReviewItem::class, 'review_id')->orderBy('segment_index');
    }

    public static function forMessage(Message $message): self
    {
        return self::query()->fromApp($message->apps_id)->fromCompany($message->companies_id)->notDeleted()
            ->where('approval_message_id', $message->getId())->firstOrFail();
    }

    public function receiver(): ReceiverWebhook
    {
        return ReceiverWebhook::getByIdFromCompanyApp($this->receiver_id, $this->company, $this->app);
    }

    public function pendingRequest(Message $message): ?ApprovalRequest
    {
        $request = $message->pendingApproval(MessageApproval::APPROVAL_TYPE);
        if ($request === null) {
            return null;
        }
        if (! $message->isLocked() || ! MessageApproval::isPending($message)
            || MessageApproval::handler($message) !== SignalReviewApprovalHandler::class
            || (int) $request->apps_id !== (int) $this->apps_id
            || (int) $request->companies_id !== (int) $this->companies_id) {
            throw new ValidationException('Invalid pending routing approval.');
        }

        return $request;
    }

    public function claimed(callable $operation): mixed
    {
        return Cache::lock('signal-review:' . $this->idempotency_key, 300)
            ->block(15, fn () => $operation($this->refresh()));
    }

    public function signal(?SignalReviewItem $item = null): InboundSignal
    {
        $data = $this->original_signal;
        $original = new InboundSignal(
            source: SignalSourceEnum::from($this->source),
            kind: ProjectIngestTypeEnum::from($data['kind']),
            externalId: $this->parent_external_id,
            title: $data['title'],
            content: $data['content'],
            occurredAt: $data['occurredAt'],
            actors: $data['actors'],
            metadata: $data['metadata'],
        );

        return $item?->segment_index ? $original->segment($item->title, $item->content, $item->segment_index) : $original;
    }

    public function projection(): array
    {
        $items = $this->items()->get(['external_id', 'status', 'suggested_project_id', 'content']);

        return [
            'version' => 2,
            'parent_external_id' => $this->parent_external_id,
            'items' => $items->map(static fn (SignalReviewItem $item): array => [
                'external_id' => $item->external_id,
                'excerpt' => $item->excerpt(),
                'status' => $item->status->value,
                'suggested_project_id' => $item->suggested_project_id,
            ])->all(),
        ];
    }
}
