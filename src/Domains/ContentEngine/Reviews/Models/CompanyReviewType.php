<?php

declare(strict_types=1);

namespace Kanvas\ContentEngine\Reviews\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\ContentEngine\Models\BaseModel;
use Override;

/**
 * @property int $id
 * @property int $companies_id
 * @property int $companies_branches_id
 * @property int $review_types_id
 * @property ?string $link
 * @property mixed $config
 * @property-read CompaniesBranches $branch
 * @property-read ReviewType $type
 */
class CompanyReviewType extends BaseModel
{
    protected $table = 'companies_review_types';
    protected $guarded = [];

    protected $casts = [
        'config' => Json::class,
    ];

    #[Override]
    public static function bootAppsIdTrait(): void
    {
        // The external mapping table may only carry the company and review type keys.
        static::creating(function (self $row): void {
            if (isset($row->apps_id)) {
                return;
            }

            $schema = $row->getConnection()->getSchemaBuilder();
            if ($schema->hasColumn($row->getTable(), 'apps_id')) {
                $row->apps_id = app(Apps::class)->getId();
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(CompaniesBranches::class, 'companies_branches_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(ReviewType::class, 'review_types_id', 'id');
    }

    /**
     * scopeCompany.
     */
    public function scopeFromCompany(Builder $query, mixed $company = null): Builder
    {
        $company = $company instanceof Companies ? $company : auth()->user()->getCurrentCompany();

        return $query->where('companies_id', $company->getId());
    }
}
