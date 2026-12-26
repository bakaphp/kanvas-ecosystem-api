<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ReviewStatusEnum;
use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\Users\Models\Users;
use Override;

/**
 * How an agent did in one lead conversation, up to its last message. Never overwritten: new messages, or a
 * review asked for again, make a new row, so the rows of a lead are its history.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $leads_id
 * @property int|null $agent_id
 * @property int|null $last_edit_version_id
 * @property int $score
 * @property ConversationVerdictEnum $verdict
 * @property int|null $message_id
 * @property int $last_message_id
 * @property list<array<string, mixed>> $findings
 * @property string|null $lesson
 * @property string|null $model
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property ReviewStatusEnum $status
 * @property string|null $note
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon $created_at
 * @property bool $is_deleted
 */
class ConversationReview extends BaseModel
{
    protected $table = 'conversation_reviews';

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'apps_id' => 'integer',
            'companies_id' => 'integer',
            'leads_id' => 'integer',
            'agent_id' => 'integer',
            'last_edit_version_id' => 'integer',
            'score' => 'integer',
            'verdict' => ConversationVerdictEnum::class,
            'message_id' => 'integer',
            'last_message_id' => 'integer',
            'findings' => Json::class,
            'period_from' => 'date',
            'period_to' => 'date',
            'status' => ReviewStatusEnum::class,
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'is_deleted' => 'boolean',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'leads_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'reviewed_by');
    }

    /**
     * A finding can appear with no new message: a customer left waiting, a tool that failed after the last reply.
     *
     * @param list<ConversationFinding> $findings what the rules see now
     */
    public function hasEvery(array $findings): bool
    {
        $saved = array_column(
            array_filter($this->findings, fn (array $finding): bool => $finding['source'] === 'rule'),
            'problem'
        );

        return array_all(
            $findings,
            fn (ConversationFinding $finding): bool => in_array($finding->problem->value, $saved, true)
        );
    }

    /**
     * A conversation reviewed again counts by its newest review, unless that one saw less: fewer days, or
     * the rules alone where the AI had read it. Dismissing it does not undo an older one a person confirmed.
     */
    public function scopeNewestPerConversation(Builder $query): Builder
    {
        return $query->whereNotExists(
            fn (QueryBuilder $newer): QueryBuilder => $newer
                ->from('conversation_reviews as newer')
                ->whereColumn('newer.apps_id', 'conversation_reviews.apps_id')
                ->whereColumn('newer.leads_id', 'conversation_reviews.leads_id')
                ->whereColumn('newer.period_from', '<=', 'conversation_reviews.period_from')
                ->whereColumn('newer.period_to', '>=', 'conversation_reviews.period_to')
                ->whereColumn('newer.id', '>', 'conversation_reviews.id')
                ->where('newer.is_deleted', 0)
                ->where(
                    fn (QueryBuilder $read): QueryBuilder => $read
                        ->whereNotNull('newer.model')
                        ->orWhereNull('conversation_reviews.model')
                )
                ->where(
                    fn (QueryBuilder $decided): QueryBuilder => $decided
                        ->where('newer.status', '!=', ReviewStatusEnum::DISMISSED->value)
                        ->orWhere('conversation_reviews.status', '!=', ReviewStatusEnum::CONFIRMED->value)
                )
        );
    }
}
