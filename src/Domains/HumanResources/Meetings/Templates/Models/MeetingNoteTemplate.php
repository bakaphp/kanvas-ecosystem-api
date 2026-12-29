<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Templates\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\HumanResources\Meetings\Models\BaseModel;

/**
 * A company's own template, or its word on a built-in one (same slug): its text when it has one,
 * and whether it is the company's default.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property string $slug
 * @property string $name
 * @property string|null $guidance
 * @property bool $is_default
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MeetingNoteTemplate extends BaseModel
{
    /** Tenant-written prompt text: capped so one template cannot crowd the transcript out of the brief. */
    public const int GUIDANCE_MAX_LENGTH = 4000;

    protected $table = 'meeting_note_templates';

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    /**
     * No soft delete on the meeting tables, so not the `getByIdFromCompanyApp()` of the trait. The
     * company goes in by id: given the model, an app key with no branch widens it to every company.
     */
    public static function getByIdInCompany(mixed $id, CompanyInterface $company, AppInterface $app): self
    {
        return self::query()
            ->whereKey($id)
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->first() ?? throw new ModelNotFoundException('No meeting note template found with ID ' . $id);
    }
}
