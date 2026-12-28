<?php

declare(strict_types=1);

namespace Kanvas\Event\Participants\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Kanvas\Event\Models\BaseModel;
use Kanvas\Event\Programs\Observers\ProgramProgressSourceObserver;
use Override;

/**
 * @property bool $counts_as_attendance false for a type that is a registration on paper only
 *                                      (interested, cancelled): it earns no program progress
 */
#[ObservedBy([ProgramProgressSourceObserver::class])]
class ParticipantType extends BaseModel
{
    protected $table = 'participant_types';
    protected $guarded = [];

    /** The column's own default, so a row just created reads the same before it is reloaded. */
    protected $attributes = [
        'counts_as_attendance' => true,
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'counts_as_attendance' => 'boolean',
        ];
    }
}
