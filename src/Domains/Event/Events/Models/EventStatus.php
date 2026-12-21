<?php

declare(strict_types=1);

namespace Kanvas\Event\Events\Models;

use Baka\Traits\DatabaseSearchableTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Contracts\ReadableAtLocation;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Models\BaseModel;
use Kanvas\Event\Programs\Observers\ProgramProgressSourceObserver;
use Override;

#[ObservedBy([ProgramProgressSourceObserver::class])]
class EventStatus extends BaseModel implements ReadableAtLocation
{
    use DatabaseSearchableTrait;

    protected $table = 'event_statuses';
    protected $guarded = [];

    protected $casts = [
        'valid_transitions' => 'array',
        'transition_validations' => 'array',
    ];

    public function scopeCancelled(Builder $query): Builder
    {
        return $query->whereRaw(
            self::cancelledKeySql($this->getTable()) . ' = ?',
            [self::cancelledKey()]
        );
    }

    /**
     * The value a status is matched on to tell it is the cancelled one: its slug, else its name.
     * A tenant whose status is named in another language marks it by setting the slug.
     */
    public static function cancelledKeySql(string $table): string
    {
        return "LOWER(COALESCE(NULLIF({$table}.slug, ''), {$table}.name))";
    }

    public static function cancelledKey(): string
    {
        return strtolower(EventStatusEnum::CANCELLED->value);
    }

    /**
     * Check if transition to another status is valid
     */
    public function canTransitionTo(EventStatus $targetStatus): bool
    {
        if (! $this->valid_transitions) {
            return true; // No restrictions defined
        }

        // Check by status ID or name
        return in_array($targetStatus->id, $this->valid_transitions) ||
               in_array($targetStatus->name, $this->valid_transitions);
    }

    /**
     * Get validation requirements for transitioning TO this status
     */
    public function getTransitionValidations(): ?array
    {
        return $this->transition_validations;
    }

    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);
        $customIndex = $app->get('app_custom_event_status_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'event_status_index');
    }

    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
        ];
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->where('apps_id', app(Apps::class)->getId());
        $user = auth()->user();

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->where('companies_id', $user->getCurrentCompany()->getId());
        }

        return $query;
    }
}
