<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Sessions\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\SystemModules\Models\SystemModules;
use Override;

/**
 * Class Session
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $channel_id
 * @property int $agents_id
 * @property string $uuid
 * @property string $canal_id
 * @property string $entity_namespace
 * @property int $entity_id
 * @property string $json
 * @property string $content;
 */
class Session extends BaseModel
{
    use UuidTrait;

    protected $table = 'sessions';
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'content' => Json::class,
            'user' => Json::class,
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agents_id');
    }

    /**
     * A channel session uuid leaves the agent out, so every agent on one channel shares it. Look up by
     * uuid through this, newest first, or a turn can bind to another agent's row — or to a stale row of
     * its own — and record into the wrong conversation.
     */
    public function scopeFromAgent(Builder $query, Agent $agent): Builder
    {
        return $query->where('agents_id', $agent->getId())->latest('id');
    }

    /**
     * One continuous agent thread per record, for turns nobody typed (a wake, a scheduled task, a
     * worker). The key is the record's tenant + identity; $extraKey widens it (per agent, so a
     * reassigned record starts fresh) and $create overrides what a new row starts with.
     *
     * @param array<string, mixed> $create
     * @param array<string, mixed> $extraKey
     */
    public static function firstOrCreateForEntity(Model $entity, array $create = [], array $extraKey = []): self
    {
        /** @var self $session */
        $session = self::firstOrCreate(
            [
                'apps_id' => $entity->apps_id,
                'companies_id' => $entity->companies_id,
                'entity_namespace' => $entity::class,
                'entity_id' => $entity->getKey(),
                ...$extraKey,
            ],
            [
                'channel_id' => null,
                'content' => '',
                'user' => [],
                ...$create,
            ],
        );

        return $session;
    }

    /**
     * The session that speaks on a channel several agents may have opened one on: the newest, so a
     * company that changed its agent is answered by the current one. Every reader of "the channel's
     * agent" goes through this, or the agent that asks and the one that answers can differ.
     */
    public function scopeAnsweringOn(Builder $query, Channel $channel): Builder
    {
        return $query
            ->fromApp($channel->app)
            ->where('channel_id', $channel->getId())
            ->notDeleted()
            ->orderByDesc('id');
    }

    /**
     * Leaves out the AI Assist sessions of a lead ("ai-assist-{id}") and of a person
     * ("ai-assist-people-{id}"): staff talking to the assistant, never the customer's conversation.
     * Whatever picks "the record's session" to write to the customer goes through this.
     */
    public function scopeWithoutAiAssist(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $canal) => $canal
                ->whereNull('canal_id')
                ->orWhere('canal_id', 'not like', SessionChannelService::createCanalId('ai-assist', '') . '%')
        );
    }

    /**
     * Staff asking the assistant about a lead or a person. What is said here never reaches the
     * customer's conversation, so whatever saves, announces or streams a turn asks this first.
     */
    public function isAiAssist(): bool
    {
        return $this->channel?->isRecordAiAssistChannel() ?? false;
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    public function entity(): ?Model
    {
        if (! $this->entity_id || ! $this->entity_namespace) {
            return null;
        }

        $legacyClassMap = SystemModules::convertLegacySystemModules($this->entity_namespace);

        return $legacyClassMap::getById($this->entity_id);
    }

    public function people(): ?People
    {
        return $this->entity_namespace === People::class
            ? $this->entity()
            : null;
    }

    /**
     * Returns the channel this session's history lives on (derived from the
     * uuid marker — sessions are created per-channel by the connector layer).
     *
     * @deprecated for outbound channel selection — use
     *             `Kanvas\Intelligence\FollowUp\Services\LeadOutboundChannelResolver`
     *             which decides outbound channel from the Lead's contacts +
     *             stage config + opt-outs, not from session history. This
     *             method remains valid for "what channel did this conversation
     *             happen on?" inspection.
     */
    public function getChannel(): ?string
    {
        if (str_contains($this->uuid, 'email')) {
            return 'email';
        } elseif (
            str_contains($this->uuid, 'twilio')
        ) {
            return 'sms';
        } elseif (str_contains($this->uuid, 'wa-chat')) {
            return 'whatsapp';
        } else {
            return null;
        }
    }
}
