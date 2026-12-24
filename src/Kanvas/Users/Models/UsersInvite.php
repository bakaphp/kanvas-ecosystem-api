<?php

declare(strict_types=1);

namespace Kanvas\Users\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\CustomFields\Traits\HasCustomFields;
use Kanvas\Models\BaseModel;

/**
 * Model UsersInvite.
 *
 * @property string $invite_hash;
 * @property int $users_id;
 * @property int $companies_id;
 * @property int $companies_branches_id;
 * @property int $role_id
 * @property int $apps_id
 * @property string $email
 * @property ?string $firstname
 * @property ?string $lastname
 * @property ?string $description
 * @property ?string $configuration
 */
class UsersInvite extends BaseModel
{
    use HasCustomFields;

    public $table = 'users_invite';

    protected $guarded = [];

    /**
     * Not deleted scope.
     */
    public function scopeCompany(Builder $query): Builder
    {
        return $query->where('companies_id', auth()->user()->getCurrentCompany()->getId());
    }

    /**
     * Admins manage every invite of the company, everyone else the ones they sent.
     */
    public function scopeReadableByCurrentUser(Builder $query): Builder
    {
        $user = auth()->user();

        return $user->isAdmin() ? $query : $query->where('users_id', $user->getId());
    }

    /**
     * Get the user that owns the UsersInvite.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'users_id');
    }

    /**
     * Belongs to company.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Companies::class, 'companies_id');
    }

    /**
     * Belongs to branch.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(CompaniesBranches::class, 'companies_branches_id');
    }
}
