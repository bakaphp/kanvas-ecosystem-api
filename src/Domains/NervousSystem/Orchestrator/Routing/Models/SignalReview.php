<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Models;

use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\NervousSystem\Models\BaseModel;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\Workflow\Models\ReceiverWebhook;

class SignalReview extends BaseModel
{
    use CascadeSoftDeletes;

    protected $table = 'orchestrator_signal_reviews';
    protected $guarded = ['id'];
    protected $cascadeDeletes = ['items'];
    protected $hidden = ['original'];

    protected function casts(): array
    {
        return ['original' => 'encrypted:array', 'next_retry_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SignalReviewItem::class, 'review_id')
            ->fromApp($this->apps_id)->fromCompany($this->companies_id)->notDeleted()->orderBy('segment_index');
    }

    public function receiver(): ReceiverWebhook
    {
        return ReceiverWebhook::getByIdFromCompanyApp($this->receiver_id, $this->company, $this->app);
    }

    public function reviewAttachment(): ?Filesystem
    {
        return $this->filesystem_id === null
            ? null
            : Filesystem::getByIdFromCompanyApp($this->filesystem_id, $this->company, $this->app);
    }

    public function signal(): InboundSignal
    {
        $data = $this->getAttribute('original');

        return new InboundSignal(
            SignalSourceEnum::from($this->source),
            ProjectIngestTypeEnum::from($data['kind']),
            $this->external_id,
            $data['title'],
            $data['content'],
            $data['occurredAt'],
            $data['actors'],
            $data['metadata'],
        );
    }

    public function projection(): array
    {
        return [
            'version' => 2,
            'review_id' => $this->getId(),
            'parent_external_id' => $this->external_id,
            'filesystem_id' => $this->filesystem_id,
            'items' => $this->items()->get()->map(fn (SignalReviewItem $item): array => $item->projection())->all(),
        ];
    }
}
