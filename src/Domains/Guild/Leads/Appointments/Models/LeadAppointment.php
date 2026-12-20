<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\Enums\LeadAppointmentStatusEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Guild\Leads\Appointments\Enums\OutreachEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Models\BaseModel;

/**
 * A CRM appointment the reconcile job has to check once its day is over. `local_date` is the day in
 * the company's timezone, the day the spec counts a showroom visit on.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $leads_id
 * @property int|null $events_id
 * @property string $provider
 * @property string $external_id
 * @property Carbon $starts_at
 * @property Carbon $local_date
 * @property LeadAppointmentStatusEnum $status
 * @property OutcomeSourceEnum|null $outcome_source
 * @property Carbon|null $last_checked_at
 * @property int $check_attempts
 * @property Carbon|null $reconciled_at
 * @property Carbon|null $owner_notified_at
 * @property OutreachEnum|null $outreach
 * @property string|null $outreach_reason
 * @property Carbon|null $outreach_at
 */
class LeadAppointment extends BaseModel
{
    protected $table = 'lead_appointments';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'local_date' => 'date',
            'status' => LeadAppointmentStatusEnum::class,
            'outcome_source' => OutcomeSourceEnum::class,
            'outreach' => OutreachEnum::class,
            'last_checked_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'owner_notified_at' => 'datetime',
            'outreach_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'leads_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'events_id');
    }

    public function scopeWithStatus(Builder $query, LeadAppointmentStatusEnum $status): Builder
    {
        return $query->where('status', $status->value);
    }

    /**
     * The time as the dealer and the customer read it, for the owner's email and the agent's message.
     */
    public function localStartTime(): string
    {
        return $this->starts_at
            ->copy()
            ->setTimezone($this->lead->company->getTimezone() ?? 'UTC')
            ->format('l, F j \a\t g:i A');
    }

    public function isPending(): bool
    {
        return $this->status === LeadAppointmentStatusEnum::PENDING;
    }
}
