<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Enums;

enum LeadAppointmentStatusEnum: string
{
    case PENDING = 'pending';
    case SHOWN = 'shown';
    case MISSED = 'missed';
    case CANCELLED = 'cancelled';
    case UNRECONCILABLE = 'unreconcilable';

    public function isOutcome(): bool
    {
        return $this === self::SHOWN || $this === self::MISSED;
    }
}
