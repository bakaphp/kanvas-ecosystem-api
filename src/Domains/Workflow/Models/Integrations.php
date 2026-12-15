<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Models;

use Baka\Casts\Json;
use Baka\Traits\DatabaseSearchableTrait;
use Baka\Traits\PublicAppScopeTrait;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Capability\Models\ToolCategory;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\EntityIntegrationHistory;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Override;

class Integrations extends BaseModel
{
    use DatabaseSearchableTrait;
    use PublicAppScopeTrait;
    use UuidTrait;

    protected $table = 'integrations';

    protected $fillable = [
        'uuid',
        'apps_id',
        'name',
        'config',
        'metadata',
        'handler',
        'type',
        'tool_category_id',
    ];

    protected $casts = [
        'config' => Json::class,
        'metadata' => Json::class,
        'is_deleted' => 'boolean',
    ];

    public function integrationCompany(): HasMany
    {
        return $this->hasMany(IntegrationsCompany::class, 'integrations_id');
    }

    public function toolCategory(): BelongsTo
    {
        return $this->belongsTo(ToolCategory::class, 'tool_category_id');
    }

    public function integrationsHistory(): HasMany
    {
        return $this->hasMany(EntityIntegrationHistory::class, 'integrations_id');
    }

    public function getIntegrationsByCompany(): Collection
    {
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        return $company->integrations()->where('integrations_id', '=', $this->getId())->get();
    }

    public function getIntegrationStatus(): Status
    {
        //@todo Add workflow status to seeds to catch the ids on enums.
        // As this is called directly from the graph we take the user from the auth.

        $user = auth()->user();
        $active = Status::getDefaultStatusByName(StatusEnum::ACTIVE->value);
        $integrations = $user->getCurrentCompany()->integrations();

        if (! $integrations->exists()) {
            return Status::getDefaultStatusByName(StatusEnum::OFFLINE->value);
        }

        if ($status = $integrations->whereNot('status_id', $active->getId())->first()) {
            return $status->status;
        };

        return $active;
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public static function search($query = '', $callback = null)
    {
        return self::traitSearch($query, $callback)
            ->whereIn('apps_id', [0, app(Apps::class)->getId()]);
    }
}
